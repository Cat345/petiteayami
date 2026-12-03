<?php declare(strict_types = 1);

namespace MailPoet\Premium\Updates;

if (!defined('ABSPATH')) exit;


/**
 * Adds Premium's language packs from translate.wordpress.com to WordPress's update list.
 *
 * Like PluginUpdater, it uses no free plugin classes.
 */
class TranslationUpdater {
  public const API_URL = 'https://translate.wordpress.com/api/translations-updates/mailpoet/';
  public const TRANSIENT_KEY_PREFIX = 'mailpoet_premium_translation_updates_';
  public const TRANSIENT_EXPIRATION = 300;
  public const FAILED = 'failed';
  // Free adds Premium's packs at priority 21; running later lets us replace them.
  public const FILTER_PRIORITY = 22;

  /** @var string */
  private $pluginFile;

  /** @var string */
  private $version;

  public function __construct(
    string $pluginFile,
    string $version
  ) {
    $this->pluginFile = $pluginFile;
    $this->version = $version;
  }

  public function init(): void {
    add_filter('pre_set_site_transient_update_plugins', [$this, 'checkForTranslations'], self::FILTER_PRIORITY);
  }

  /**
   * @param mixed $transient
   * @return mixed
   */
  public function checkForTranslations($transient) {
    if (!$transient instanceof \stdClass) {
      return $transient;
    }
    $locales = array_values(array_unique((array)apply_filters('plugins_update_check_locales', array_values(get_available_languages()))));
    if (empty($locales)) {
      return $transient;
    }
    $languagePacks = $this->getAvailableTranslations($locales);
    if ($languagePacks === null) {
      return $transient;
    }

    $translations = array_filter((array)($transient->translations ?? []), function ($translation): bool {
      return !is_array($translation) || ($translation['slug'] ?? null) !== PluginUpdater::SLUG;
    });
    $transient->translations = array_merge(array_values($translations), $this->selectUpdatesToInstall($languagePacks));
    return $transient;
  }

  /**
   * @param string[] $locales
   * @return array<mixed>|null
   */
  private function getAvailableTranslations(array $locales): ?array {
    $body = wp_json_encode([
      'locales' => $locales,
      'plugins' => [PluginUpdater::SLUG => ['version' => PluginUpdater::readVersion($this->pluginFile, $this->version)]],
    ]);
    if ($body === false) {
      return null;
    }
    $cacheKey = self::TRANSIENT_KEY_PREFIX . md5($body);
    $data = get_transient($cacheKey);
    if ($data === self::FAILED) {
      return null;
    }
    if (!is_array($data)) {
      $data = $this->fetchTranslations($body, 10 + intdiv(count($locales), 10));
      // A slow or failing API would otherwise be asked again on every admin page that checks.
      set_transient($cacheKey, $data ?? self::FAILED, self::TRANSIENT_EXPIRATION);
      if ($data === null) {
        return null;
      }
    }
    $packs = $data[PluginUpdater::SLUG] ?? [];
    return is_array($packs) ? $packs : [];
  }

  /**
   * @return array<mixed>|null
   */
  private function fetchTranslations(string $body, int $timeout): ?array {
    $response = wp_remote_post(self::API_URL, [
      'body' => $body,
      'headers' => ['Content-Type' => 'application/json'],
      'timeout' => $timeout,
    ]);
    if (wp_remote_retrieve_response_code($response) !== 200) {
      return null;
    }
    $decoded = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($decoded) || ($decoded['success'] ?? true) === false || !isset($decoded['data']) || !is_array($decoded['data'])) {
      return null;
    }
    return $decoded['data'];
  }

  /**
   * @param array<mixed> $languagePacks
   * @return array<int, array<string, mixed>>
   */
  private function selectUpdatesToInstall(array $languagePacks): array {
    $installed = wp_get_installed_translations('plugins')[PluginUpdater::SLUG] ?? [];
    $updates = [];
    foreach ($languagePacks as $pack) {
      $locale = is_array($pack) ? ($pack['wp_locale'] ?? null) : null;
      $modified = is_array($pack) ? ($pack['last_modified'] ?? null) : null;
      if (!is_string($locale) || !is_string($modified) || !isset($pack['version'], $pack['package'])) {
        continue;
      }
      $installedRevision = $installed[$locale]['PO-Revision-Date'] ?? null;
      if (is_string($installedRevision) && strtotime($modified) <= strtotime($installedRevision)) {
        continue;
      }
      $updates[] = [
        'type' => 'plugin',
        'slug' => PluginUpdater::SLUG,
        'language' => $locale,
        'version' => $pack['version'],
        'updated' => $modified,
        'package' => $pack['package'],
        'autoupdate' => true,
      ];
    }
    return $updates;
  }
}
