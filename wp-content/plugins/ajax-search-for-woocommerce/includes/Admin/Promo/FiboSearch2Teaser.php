<?php

namespace DgoraWcas\Admin\Promo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FiboSearch2Teaser {

	const URL = 'https://fibosearch.com/fibosearch-2-early-access/?utm_source=wp-admin&utm_medium=referral&utm_campaign=fibosearch-2-early-access&utm_gen=utmdc';

	const IMAGE_PATH = 'assets/img/fibosearch-2-early-access.gif';

	const DISMISS_META_KEY = 'dgwt_wcas_dismiss_fibosearch_2_early_access';

	const DISMISS_AJAX_ACTION = 'dgwt_wcas_dismiss_fibosearch_2_early_access';

	/**
	 * @var NoticePolicy
	 */
	private $policy;

	public function __construct() {
		$this->policy = new NoticePolicy();

		add_action( 'current_screen', [ $this, 'maybeDisplayNotice' ] );
		add_action( 'wp_ajax_' . self::DISMISS_AJAX_ACTION, [ $this, 'dismissNotice' ] );
		add_action( 'admin_head', [ $this, 'loadStyle' ] );
		add_action( 'admin_footer', [ $this, 'printDismissJS' ] );
	}

	private function shouldShowNotice(): bool {
		return $this->policy->shouldShowFiboSearch2Teaser();
	}

	public function maybeDisplayNotice(): void {
		if ( ! $this->shouldShowNotice() ) {
			return;
		}

		add_action( 'admin_notices', [ $this, 'displayNotice' ] );
	}

	public function displayNotice(): void {
		?>
		<div class="notice notice-info dgwt-wcas-notice dgwt-wcas-fs2-teaser">
			<div class="dgwt-wcas-fs2-teaser__content">
				<h2 class="dgwt-wcas-fs2-teaser__title"><?php esc_html_e( 'Get early access to FiboSearch 2', 'ajax-search-for-woocommerce' ); ?></h2>
				<p class="dgwt-wcas-fs2-teaser__text"><?php esc_html_e( 'FiboSearch 2 brings a new look and new ways to help shoppers find products. We\'re inviting the first stores in small groups. Join early to discover the new features before everyone else. Once you switch, our team will personally check your store to make sure it works great.', 'ajax-search-for-woocommerce' ); ?></p>
				<div class="dgwt-wcas-fs2-teaser__actions">
					<a class="button-primary dgwt-wcas-fs2-teaser__button" href="<?php echo esc_url( self::URL ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Sign up for early access', 'ajax-search-for-woocommerce' ); ?>
					</a>
				</div>
			</div>
			<div class="dgwt-wcas-fs2-teaser__media">
				<button class="dgwt-wcas-fs2-teaser__preview js-dgwt-fs2-teaser-preview" type="button" aria-label="<?php esc_attr_e( 'Enlarge the FiboSearch 2 preview', 'ajax-search-for-woocommerce' ); ?>">
					<img
						src="<?php echo esc_url( DGWT_WCAS_URL . self::IMAGE_PATH ); ?>"
						alt="<?php esc_attr_e( 'FiboSearch 2 search suggestions in a store', 'ajax-search-for-woocommerce' ); ?>"
						width="320"
						height="180"
					/>
				</button>
			</div>
			<button class="dgwt-wcas-fs2-teaser__dismiss js-dgwt-fs2-teaser-dismiss" type="button" aria-label="<?php esc_attr_e( 'Close', 'ajax-search-for-woocommerce' ); ?>">
				<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false">
					<path d="M12 13.06l3.712 3.713 1.061-1.06L13.061 12l3.712-3.712-1.06-1.06L12 10.938 8.288 7.227l-1.061 1.06L10.939 12l-3.712 3.712 1.06 1.061L12 13.061z"></path>
				</svg>
			</button>
			<dialog class="dgwt-wcas-fs2-teaser__dialog">
				<img
					src="<?php echo esc_url( DGWT_WCAS_URL . self::IMAGE_PATH ); ?>"
					alt="<?php esc_attr_e( 'FiboSearch 2 search suggestions in a store', 'ajax-search-for-woocommerce' ); ?>"
				/>
				<form method="dialog">
					<button class="button" type="submit"><?php esc_html_e( 'Close', 'ajax-search-for-woocommerce' ); ?></button>
				</form>
			</dialog>
		</div>
		<?php
	}

	public function dismissNotice(): void {
		if ( ! is_user_logged_in() ) {
			wp_die( -1, 403 );
		}

		check_ajax_referer( self::DISMISS_AJAX_ACTION );

		update_user_meta( get_current_user_id(), self::DISMISS_META_KEY, 1 );

		wp_send_json_success();
	}

	public function printDismissJS(): void {
		if ( ! $this->shouldShowNotice() ) {
			return;
		}
		?>
		<script>
			(function ($) {
				$(document).on('click', '.js-dgwt-fs2-teaser-dismiss', function () {
					var $box = $(this).closest('.dgwt-wcas-fs2-teaser');

					$box.fadeOut(250, function () {
						$box.remove();
					});

					$.ajax({
						url: ajaxurl,
						data: {
							_wpnonce: '<?php echo esc_js( wp_create_nonce( self::DISMISS_AJAX_ACTION ) ); ?>',
							action: '<?php echo esc_js( self::DISMISS_AJAX_ACTION ); ?>'
						}
					});
				});

				$(document).on('click', '.js-dgwt-fs2-teaser-preview', function () {
					var dialog = $(this).closest('.dgwt-wcas-fs2-teaser').find('.dgwt-wcas-fs2-teaser__dialog').get(0);

					if (dialog && typeof dialog.showModal === 'function') {
						dialog.showModal();
					}
				});
			}(jQuery));
		</script>
		<?php
	}

	public function loadStyle(): void {
		if ( ! $this->shouldShowNotice() ) {
			return;
		}

		wp_enqueue_style( 'dgwt-wcas-admin-style' );
	}
}
