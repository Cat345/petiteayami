<?php declare(strict_types = 1);

namespace MailPoet\Premium\Abilities;

if (!defined('ABSPATH')) exit;


use MailPoet\DI\ContainerWrapper;
use MailPoet\WP\Functions as WPFunctions;

/**
 * Registers the MailPoet Premium abilities in the MailPoet category of the core Abilities API.
 * The abilities are built only when WordPress sets up its registry, not on every request.
 */
class AbilitiesRegistrar {
  /** @var WPFunctions */
  private $wp;

  /** @var ContainerWrapper */
  private $container;

  public function __construct(
    WPFunctions $wp,
    ContainerWrapper $container
  ) {
    $this->wp = $wp;
    $this->container = $container;
  }

  public function init(): void {
    $this->wp->addAction('wp_abilities_api_init', [$this, 'registerAbilities']);
  }

  public function registerAbilities(): void {
    $this->container->get(NewsletterReportAbility::class)->register();
  }
}
