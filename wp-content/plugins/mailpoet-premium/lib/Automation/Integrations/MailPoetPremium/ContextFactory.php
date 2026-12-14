<?php declare(strict_types = 1);

namespace MailPoet\Premium\Automation\Integrations\MailPoetPremium;

if (!defined('ABSPATH')) exit;


use MailPoet\CustomFields\CustomFieldsRepository;
use MailPoet\Entities\CustomFieldEntity;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\TagEntity;
use MailPoet\Newsletter\NewslettersRepository;
use MailPoet\Tags\TagRepository;
use MailPoet\WP\Functions as WPFunctions;

class ContextFactory {
  /** @var CustomFieldsRepository */
  private $customFieldsRepository;

  /** @var NewslettersRepository */
  private $newslettersRepository;

  /** @var TagRepository  */
  private $tagRepository;

  /** @var WPFunctions */
  private $wp;

  public function __construct(
    CustomFieldsRepository $customFieldsRepository,
    NewslettersRepository $newslettersRepository,
    TagRepository $tagRepository,
    WPFunctions $wp
  ) {
    $this->customFieldsRepository = $customFieldsRepository;
    $this->newslettersRepository = $newslettersRepository;
    $this->tagRepository = $tagRepository;
    $this->wp = $wp;
  }

  /** @return mixed[] */
  public function getContextData(): array {
    return [
      'newsletter_list' => array_map(function (NewsletterEntity $newsletter) {
        return [
          'id' => $newsletter->getId(),
          'subject' => $newsletter->getSubject(),
          'type' => $newsletter->getType(),
          'sent_at' => $newsletter->getSentAt(),
        ];
      }, $this->newslettersRepository->getStandardAndAutomationNewsletterList()),
      'custom_fields' => array_map(function (CustomFieldEntity $customField) {
        return $this->buildCustomField($customField);
      }, $this->customFieldsRepository->findAll()),
      'tags' => array_map(function(TagEntity $tag) {
        return $this->buildTagField($tag);
      }, $this->tagRepository->findAll()),
    ];
  }

  /**
   * @param TagEntity $tag
   * @return array{id:int|null,name:string}
   */
  private function buildTagField(TagEntity $tag): array {
    return [
      'id' => $tag->getId(),
      'name' => $tag->getName(),
    ];
  }

  /** @return mixed[] */
  private function buildCustomField(CustomFieldEntity $customField): array {
    $params = $customField->getParams() ?? [];
    $data = [
      'id' => $customField->getId(),
      'name' => $customField->getName(),
      'type' => $customField->getType(),
      'params' => [
        'label' => $params['label'] ?? '',
        'required' => (bool)($params['required'] ?? false),
      ],
    ];

    if (isset($params['validate']) && $params['validate'] !== '') {
      $data['params']['validate'] = $params['validate'];
    }

    if (isset($params['values'])) {
      // A checkbox value is a label stored as HTML, and the editor shows it as plain text.
      // Radio and select values are plain text and get saved to the subscriber, so they stay as stored.
      $isCheckbox = $customField->getType() === CustomFieldEntity::TYPE_CHECKBOX;
      $data['params']['values'] = array_map(function (array $value) use ($isCheckbox) {
        return [
          'value' => $isCheckbox
            ? html_entity_decode($this->wp->wpStripAllTags((string)$value['value']), ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : $value['value'],
          'is_checked' => (bool)($value['is_checked'] ?? false),
        ];
      }, $params['values']);
    }

    if (isset($params['date_type'])) {
      $data['params']['date_type'] = $params['date_type'];
    }

    if (isset($params['date_format'])) {
      $data['params']['date_format'] = $params['date_format'];
    }

    return $data;
  }
}
