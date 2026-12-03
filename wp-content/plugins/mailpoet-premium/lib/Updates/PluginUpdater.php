<?php declare(strict_types = 1);

namespace MailPoet\Premium\Updates;

if (!defined('ABSPATH')) exit;


/**
 * Offers Premium updates and plugin details from release.mailpoet.com.
 *
 * It runs before Premium checks the free plugin version, so it uses WordPress
 * functions directly and no free plugin classes: they may be from another release.
 */
class PluginUpdater {
  public const SLUG = 'mailpoet-premium';
  public const RELEASE_URL = 'https://release.mailpoet.com/';
  public const PRODUCTS_URL = self::RELEASE_URL . 'products/';
  public const SETTINGS_TABLE = 'settings';

  /** @var string */
  private $pluginBasename;

  /** @var string */
  private $pluginFile;

  /** @var string */
  private $version;

  /** @var array<string, array<mixed>|null> */
  private $responses = [];

  public function __construct(
    string $pluginFile,
    string $version
  ) {
    $this->pluginFile = $pluginFile;
    $this->pluginBasename = plugin_basename($pluginFile);
    $this->version = $version;
  }

  public function init(): void {
    // Not core's `update_plugins_{hostname}` filter: core skips it when WordPress.org can't be reached.
    add_filter('pre_set_site_transient_update_plugins', [$this, 'checkForUpdate']);
    // Runs after free's Installer (priority 10) and only answers when free didn't.
    add_filter('plugins_api', [$this, 'getPluginInformation'], 20, 3);
    // phpcs:ignore WordPressVIPMinimum.Hooks.RestrictedHooks.http_request_args -- Adds the key to release.mailpoet.com requests only; timeouts are untouched.
    add_filter('http_request_args', [$this, 'authenticateReleaseRequests'], 10, 2);
  }

  /**
   * @param mixed $transient
   * @return mixed
   */
  public function checkForUpdate($transient) {
    if (!$transient instanceof \stdClass || $this->shouldSkip()) {
      return $transient;
    }
    $update = $this->getUpdate();
    if ($update === null) {
      return $transient;
    }

    $response = isset($transient->response) && is_array($transient->response) ? $transient->response : [];
    $noUpdate = isset($transient->no_update) && is_array($transient->no_update) ? $transient->no_update : []; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    unset($response[$this->pluginBasename], $noUpdate[$this->pluginBasename]);
    if (version_compare((string)$update->new_version, $this->getInstalledVersion(), '>')) { // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      $response[$this->pluginBasename] = $update;
    } else {
      $noUpdate[$this->pluginBasename] = $update;
    }
    $transient->response = $response;
    $transient->no_update = $noUpdate; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    return $transient;
  }

  public function getUpdate(): ?\stdClass {
    $freeVersion = $this->getFreeVersion();
    if ($freeVersion === null) {
      return null;
    }
    $latest = $this->requestPluginInformation(self::SLUG . '/latest');
    if ($latest === null || !isset($latest['new_version']) || !is_string($latest['new_version'])) {
      return null;
    }
    $latest = $this->getCompatibleVersion($latest, $freeVersion);
    $latest['slug'] = $latest['slug'] ?? self::SLUG;
    $latest['plugin'] = $this->pluginBasename;
    // WordPress keeps language packs in their own list, not on the plugin row.
    unset($latest['translations'], $latest['compatibility']);
    return (object)$latest;
  }

  /**
   * @param mixed $result
   * @param mixed $action
   * @param mixed $args
   * @return mixed
   */
  public function getPluginInformation($result, $action = '', $args = null) {
    // Free's Installer answers first and returns null when its request fails.
    if (
      ($result !== false && $result !== null)
      || $action !== 'plugin_information'
      || !is_object($args)
      || !isset($args->slug)
      || $args->slug !== self::SLUG
      || $this->getFreeVersion() === null
    ) {
      return $result;
    }
    $information = $this->requestPluginInformation(self::SLUG);
    // Core only falls back to WordPress.org on false, and fails on null.
    return isset($information['name']) ? (object)$information : ($result ?? false);
  }

  /**
   * Hooked to `http_request_args`, which any code can apply with any values.
   *
   * @param mixed $args
   * @param mixed $url
   * @return mixed
   */
  public function authenticateReleaseRequests($args, $url) {
    if (!is_array($args) || !is_string($url) || strpos($url, self::RELEASE_URL) !== 0) {
      return $args;
    }
    $args['method'] = 'POST';
    $args['redirection'] = 0;
    $args['body'] = array_merge((array)($args['body'] ?? []), ['api_key' => $this->getPremiumKey()]);
    return $args;
  }

  /**
   * Never offer a Premium ahead of the installed free plugin's major.minor.
   *
   * @param array<mixed> $latest
   * @return array<mixed>
   */
  public function getCompatibleVersion(array $latest, string $freeVersion): array {
    $freeMinor = self::getMinorVersion($freeVersion);
    $latestVersion = $latest['new_version'] ?? null;
    if (!is_string($latestVersion) || version_compare($freeMinor, self::getMinorVersion($latestVersion), '>=')) {
      return $latest;
    }
    $latest['new_version'] = $freeMinor . '.0';
    $latest['package'] = empty($latest['package']) ? '' : self::buildDownloadUrl($latest['new_version']);
    return $latest;
  }

  public static function buildDownloadUrl(string $version): string {
    return sprintf(self::RELEASE_URL . 'downloads/mailpoet-premium/%s/mailpoet-premium.zip', rawurlencode($version));
  }

  public static function getMinorVersion(string $version): string {
    $parts = explode('.', $version);
    return $parts[0] . '.' . ($parts[1] ?? '0');
  }

  /**
   * Plain $wpdb, not free's settings code or Doctrine, for the reason in the class docblock.
   */
  public function getPremiumKey(): string {
    global $wpdb;
    $table = $wpdb->prefix . apply_filters('mailpoet_db_prefix', 'mailpoet_') . self::SETTINGS_TABLE;
    // The table is missing until free has run once; a missing key only means no update.
    $suppressed = $wpdb->suppress_errors(true);
    $value = $wpdb->get_var($wpdb->prepare('SELECT value FROM %i WHERE name = %s', $table, 'premium'));
    $wpdb->suppress_errors($suppressed);
    $settings = is_string($value) && is_serialized($value) ? unserialize($value, ['allowed_classes' => false]) : null;
    $key = is_array($settings) ? ($settings['premium_key'] ?? '') : '';
    return is_string($key) ? $key : '';
  }

  /**
   * Right after an update the files on disk are newer than the code loaded in this request.
   */
  public static function readVersion(string $pluginFile, string $loadedVersion): string {
    $version = $pluginFile !== '' && is_readable($pluginFile) ? (get_plugin_data($pluginFile, false, false)['Version'] ?? '') : '';
    return is_string($version) && $version !== '' ? $version : $loadedVersion;
  }

  protected function getInstalledVersion(): string {
    return self::readVersion($this->pluginFile, $this->version);
  }

  protected function getFreeVersion(): ?string {
    if (!defined('MAILPOET_VERSION') || !is_string(MAILPOET_VERSION) || MAILPOET_VERSION === '') {
      return null;
    }
    return self::readVersion($this->getFreeFile(), MAILPOET_VERSION);
  }

  /**
   * Only the active copy: an inactive newer copy would offer a Premium that then pauses.
   */
  protected function getFreeFile(): string {
    $plugin = 'mailpoet/mailpoet.php';
    return is_plugin_active($plugin) ? WP_PLUGIN_DIR . '/' . $plugin : '';
  }

  /**
   * The release zip unpacks into `mailpoet-premium/`, so an update would replace a renamed
   * folder and leave the plugin deactivated.
   */
  protected function shouldSkip(): bool {
    return dirname($this->pluginBasename) !== self::SLUG || $this->isManagedByPlatform();
  }

  /**
   * WordPress.com links its own Premium copy into the plugins folder and updates it.
   */
  protected function isManagedByPlatform(): bool {
    return is_link(WP_PLUGIN_DIR . '/' . dirname($this->pluginBasename));
  }

  /**
   * Premium asks once per path and page load: WordPress saves the update list twice per check.
   *
   * @return array<mixed>|null
   */
  private function requestPluginInformation(string $path): ?array {
    if (!array_key_exists($path, $this->responses)) {
      $this->responses[$path] = $this->fetchPluginInformation($path);
    }
    return $this->responses[$path];
  }

  /**
   * @return array<mixed>|null
   */
  private function fetchPluginInformation(string $path): ?array {
    $response = wp_remote_post(self::PRODUCTS_URL . $path, [
      'timeout' => 10,
      'httpversion' => '1.0',
      'body' => ['license' => $this->getPremiumKey()],
    ]);
    if (wp_remote_retrieve_response_code($response) !== 200) {
      return null;
    }
    // WordPress reads nested fields (sections, icons, translations) as arrays.
    $information = json_decode(wp_remote_retrieve_body($response), true);
    return is_array($information) ? $information : null;
  }
}
