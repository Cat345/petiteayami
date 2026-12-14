<?php declare(strict_types = 1);

namespace MailPoet\Premium\Abilities;

if (!defined('ABSPATH')) exit;


use MailPoet\Abilities\AbilitiesRegistrar;
use MailPoet\Abilities\NewsletterReportSummary;
use MailPoet\Config\AccessControl;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Newsletter\NewslettersRepository;
use MailPoet\Premium\Newsletter\Stats\ClickedLinks;
use MailPoet\Premium\Newsletter\Stats\PurchasedProductsListing;
use MailPoet\Premium\Util\License\DetailedAnalyticsGuard;
use MailPoet\WooCommerce\Helper as WooCommerceHelper;
use MailPoet\WP\Functions as WPFunctions;

/**
 * The report of one sent newsletter for AI agents: the summary of the campaign listing
 * plus the Clicked Links and Products Sold tabs of the stats page, read from the same
 * listings as those tabs. Aggregates only, no subscriber data.
 */
class NewsletterReportAbility {
  public const NAME = 'mailpoet/get-newsletter-report';

  /** The first page of each tab, in the tab's default order. */
  private const LIST_LIMIT = 20;

  /** @var NewslettersRepository */
  private $newslettersRepository;

  /** @var NewsletterReportSummary */
  private $summary;

  /** @var ClickedLinks */
  private $clickedLinks;

  /** @var PurchasedProductsListing */
  private $purchasedProducts;

  /** @var DetailedAnalyticsGuard */
  private $detailedAnalyticsGuard;

  /** @var WooCommerceHelper */
  private $wooCommerceHelper;

  /** @var WPFunctions */
  private $wp;

  public function __construct(
    NewslettersRepository $newslettersRepository,
    NewsletterReportSummary $summary,
    ClickedLinks $clickedLinks,
    PurchasedProductsListing $purchasedProducts,
    DetailedAnalyticsGuard $detailedAnalyticsGuard,
    WooCommerceHelper $wooCommerceHelper,
    WPFunctions $wp
  ) {
    $this->newslettersRepository = $newslettersRepository;
    $this->summary = $summary;
    $this->clickedLinks = $clickedLinks;
    $this->purchasedProducts = $purchasedProducts;
    $this->detailedAnalyticsGuard = $detailedAnalyticsGuard;
    $this->wooCommerceHelper = $wooCommerceHelper;
    $this->wp = $wp;
  }

  public function register(): void {
    $this->wp->registerAbility(self::NAME, [
      'label' => __('Get MailPoet newsletter report', 'mailpoet-premium'),
      'description' => __('The report of one sent MailPoet newsletter: the summary statistics of mailpoet/list-recent-newsletters, the most clicked links with unique clicks, and the products sold through the email when WooCommerce is active. Find ids in mailpoet/list-recent-newsletters. Compare newsletters by reading their reports one by one. Contains no subscriber data.', 'mailpoet-premium'),
      'category' => AbilitiesRegistrar::CATEGORY,
      'input_schema' => [
        'type' => 'object',
        'required' => ['id'],
        'additionalProperties' => false,
        'properties' => [
          'id' => [
            'type' => 'integer',
            'minimum' => 1,
            'description' => __('Newsletter id.', 'mailpoet-premium'),
          ],
        ],
      ],
      'output_schema' => $this->getOutputSchema(),
      'execute_callback' => [$this, 'execute'],
      'permission_callback' => [$this, 'hasPermission'],
      'meta' => AbilitiesRegistrar::getReadOnlyMeta(),
    ]);
  }

  public function hasPermission(): bool {
    return $this->wp->currentUserCan(AccessControl::PERMISSION_MANAGE_EMAILS);
  }

  /**
   * @param array<string, mixed>|object|null $input
   * @return array<string, mixed>|\WP_Error
   */
  public function execute($input = null) {
    $id = ((array)$input)['id'] ?? null;
    // Schema validation lets a numeric string through as an integer.
    $newsletter = is_numeric($id) ? $this->newslettersRepository->findOneById((int)$id) : null;
    if (!$newsletter instanceof NewsletterEntity || !$this->isReported($newsletter)) {
      return new \WP_Error(
        'mailpoet_newsletter_report_not_found',
        __('There is no sent newsletter with this id. Find ids in mailpoet/list-recent-newsletters.', 'mailpoet-premium'),
        ['status' => 404]
      );
    }

    $detailedStatisticsAvailable = !$this->detailedAnalyticsGuard->isRestricted();
    $report = $this->summary->getItems([$newsletter], $detailedStatisticsAvailable)[0];
    $report['clicked_links'] = $detailedStatisticsAvailable ? $this->getClickedLinks($newsletter) : null;
    $report['products_sold'] = $detailedStatisticsAvailable && $this->wooCommerceHelper->isWooCommerceActive()
      ? $this->getProductsSold($newsletter)
      : null;
    $report['detailed_statistics_available'] = $detailedStatisticsAvailable;
    return $report;
  }

  /** The newsletters mailpoet/list-recent-newsletters lists: sent one-off campaigns. */
  private function isReported(NewsletterEntity $newsletter): bool {
    return $newsletter->getType() === NewsletterEntity::TYPE_STANDARD
      && $newsletter->getStatus() === NewsletterEntity::STATUS_SENT
      && $newsletter->getDeletedAt() === null;
  }

  /** @return array{total: int, items: array<int, array{url: string, clicks: int}>} */
  private function getClickedLinks(NewsletterEntity $newsletter): array {
    $listing = $this->clickedLinks->get($this->getListingParameters($newsletter, 'cnt'));
    return [
      'total' => $listing['count'],
      'items' => array_map(function (array $item): array {
        return [
          'url' => $this->toString($item['url'] ?? null),
          'clicks' => $this->toInt($item['cnt'] ?? null),
        ];
      }, $listing['items']),
    ];
  }

  /** @return array{total: int, currency: string, items: array<int, array{product_id: int, name: string, quantity: int, total: float}>} */
  private function getProductsSold(NewsletterEntity $newsletter): array {
    $listing = $this->purchasedProducts->get($this->getListingParameters($newsletter, 'count'));
    // The tab shows totals in the store's price decimals.
    $priceDecimals = $this->wooCommerceHelper->wcGetPriceDecimals();
    return [
      'total' => $listing['count'],
      'currency' => $this->toString($this->wooCommerceHelper->getWoocommerceCurrency()),
      'items' => array_map(function (array $item) use ($priceDecimals): array {
        return [
          'product_id' => $this->toInt($item['product_id'] ?? null),
          'name' => $this->toString($item['name'] ?? null),
          'quantity' => $this->toInt($item['count'] ?? null),
          'total' => is_numeric($item['total'] ?? null) ? round((float)$item['total'], $priceDecimals) : 0.0,
        ];
      }, $listing['items']),
    ];
  }

  /** @param mixed $value */
  private function toInt($value): int {
    return is_numeric($value) ? (int)$value : 0;
  }

  /** @param mixed $value */
  private function toString($value): string {
    return is_scalar($value) ? (string)$value : '';
  }

  /** @return array{params: array{id: int}, offset: int, limit: int, sort_by: string, sort_order: string} */
  private function getListingParameters(NewsletterEntity $newsletter, string $sortBy): array {
    return [
      'params' => ['id' => (int)$newsletter->getId()],
      'offset' => 0,
      'limit' => self::LIST_LIMIT,
      'sort_by' => $sortBy,
      'sort_order' => 'desc',
    ];
  }

  /** @return array<string, mixed> */
  private function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => array_merge($this->summary->getItemSchemaProperties(), [
        'clicked_links' => [
          'type' => ['object', 'null'],
          'description' => __('The most clicked links, by unique clicks, as on the Clicked Links tab of the report. total is the number of clicked links, items holds the first 20. Null when the plan does not include detailed analytics.', 'mailpoet-premium'),
          'properties' => [
            'total' => ['type' => 'integer'],
            'items' => [
              'type' => 'array',
              'items' => [
                'type' => 'object',
                'properties' => [
                  'url' => ['type' => 'string', 'description' => __('The link as stored; MailPoet links such as the unsubscribe link appear as shortcodes in square brackets, e.g. [link:subscription_unsubscribe_url] or [mailpoet/subscription-unsubscribe-url].', 'mailpoet-premium')],
                  'clicks' => ['type' => 'integer', 'description' => __('Unique subscribers who clicked the link.', 'mailpoet-premium')],
                ],
              ],
            ],
          ],
        ],
        'products_sold' => [
          'type' => ['object', 'null'],
          'description' => __('Products in WooCommerce orders attributed to the email, by quantity, as on the Products Sold tab of the report. total is the number of products, items holds the first 20; totals are in currency. Item totals are after coupon discounts, without shipping and tax, and partial refunds are not subtracted, so they can differ from revenue, which is the order total including shipping and tax, minus refunds. Fully refunded orders count in neither. Null when WooCommerce is not active or the plan does not include detailed analytics.', 'mailpoet-premium'),
          'properties' => [
            'total' => ['type' => 'integer'],
            'currency' => ['type' => 'string'],
            'items' => [
              'type' => 'array',
              'items' => [
                'type' => 'object',
                'properties' => [
                  'product_id' => ['type' => 'integer'],
                  'name' => ['type' => 'string'],
                  'quantity' => ['type' => 'integer'],
                  'total' => ['type' => 'number'],
                ],
              ],
            ],
          ],
        ],
        'detailed_statistics_available' => [
          'type' => 'boolean',
          'description' => __('False when the plan does not include detailed analytics, so unsubscribe_reasons, clicked_links and products_sold are left out.', 'mailpoet-premium'),
        ],
      ]),
    ];
  }
}
