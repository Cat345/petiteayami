<?php
// Exit if accessed directly
if ( ! defined( 'DGWT_WCAS_FILE' ) ) {
	exit;
}

// Hide the theme's native search form from the first paint until the footer
// script swaps FiboSearch in (which tags it with .dgwt-wcas-greenmart-*).
// Without this the native GreenMart search bar flashes on load and is then
// replaced. visibility:hidden keeps its space so there is no layout shift, and
// the <noscript> fallback leaves the native search usable when JS is off.
add_action(
	'wp_head',
	function () {
		?>
	<style>
		.tbay-search-form:not(.dgwt-wcas-greenmart-desktop):not(.dgwt-wcas-greenmart-mobile) {
			visibility: hidden;
		}
	</style>
	<noscript>
		<style>
			.tbay-search-form:not(.dgwt-wcas-greenmart-desktop):not(.dgwt-wcas-greenmart-mobile) {
				visibility: visible;
			}
		</style>
	</noscript>
		<?php
	},
	5
);

add_action(
	'wp_footer',
	function () {
		// Render FiboSearch markup hidden, then move it into the theme's search slots.
		echo '<div id="wcas-greenmart-desktop" style="display: none;">' . do_shortcode( '[fibosearch]' ) . '</div>';
		echo '<div id="wcas-greenmart-mobile" style="display: none;">' . do_shortcode( '[fibosearch]' ) . '</div>';
		?>
	<script>
		(function () {
			var desktopHomeParent = null;

			// FiboSearch "Icon" / "Icon on mobile|desktop" layouts render the
			// desktop search as a magnifier - always, or responsively for the
			// flexible ones. Whenever it is an icon, move it into the right-hand
			// account cluster (beside Hello/Login + cart), the conventional spot
			// for a header search icon; when it is a full bar again, put it back
			// in its original column slot. The flexible layouts flip between the
			// two on resize, so this also runs on resize and whenever FiboSearch
			// toggles the layout class. It only writes to the DOM when the placement
			// has to change: the observer below watches the class attribute, and even
			// classList.add() of a class the form already has queues a mutation record.
			function syncIconPlacement() {
				var form = document.querySelector('.dgwt-wcas-greenmart-desktop');
				if (!form) {
					return;
				}
				var wrapp = form.querySelector('.dgwt-wcas-search-wrapp');
				var isIcon = !!(wrapp && wrapp.classList.contains('dgwt-wcas-layout-icon'));
				var account = document.querySelector('.header-inner .acount');

				if (isIcon && account && account.parentNode) {
					if (form.nextElementSibling !== account) {
						account.parentNode.insertBefore(form, account);
					}
					if (!form.classList.contains('dgwt-wcas-greenmart-icon-account')) {
						form.classList.add('dgwt-wcas-greenmart-icon-account');
					}
				} else if (!isIcon && form.classList.contains('dgwt-wcas-greenmart-icon-account')) {
					if (desktopHomeParent) {
						desktopHomeParent.appendChild(form);
					}
					form.classList.remove('dgwt-wcas-greenmart-icon-account');
				}
			}

			function run() {
				var desktopHolder = document.querySelector('#wcas-greenmart-desktop');
				var mobileHolder  = document.querySelector('#wcas-greenmart-mobile');
				var desktopHtml   = desktopHolder ? desktopHolder.innerHTML : '';
				var mobileHtml    = mobileHolder ? mobileHolder.innerHTML : '';

				// Swap every native search form with FiboSearch, keeping the theme
				// ".tbay-search-form" wrapper for layout/width. The mobile off-canvas
				// forms live inside ".search-device"; everything else is a desktop
				// header form (works across all GreenMart header layouts v1-v8, whose
				// columns use different classes: .search, .box-search-4, .box-search-5…).
				document.querySelectorAll('.tbay-search-form').forEach(function (form) {
					if (form.closest('.search-device')) {
						if (mobileHtml) {
							form.innerHTML = mobileHtml;
						}
						form.classList.add('dgwt-wcas-greenmart-mobile');
					} else {
						if (desktopHtml) {
							form.innerHTML = desktopHtml;
						}
						form.classList.add('dgwt-wcas-greenmart-desktop');
					}
				});

				if (desktopHolder) desktopHolder.remove();
				if (mobileHolder) mobileHolder.remove();

				// Remember the desktop search's original column slot so we can
				// move it back there when it is a bar again, then place it.
				var desktopForm = document.querySelector('.dgwt-wcas-greenmart-desktop');
				if (desktopForm && !desktopHomeParent) {
					desktopHomeParent = desktopForm.parentNode;
				}
				syncIconPlacement();
			}

			if (document.readyState !== 'loading') {
				run();
			} else {
				document.addEventListener('DOMContentLoaded', run);
			}

			// Flexible layouts decide icon-vs-bar on load (after FiboSearch
			// initialises) and re-decide on resize - re-sync for both.
			window.addEventListener('load', syncIconPlacement);
			var resizeTimer;
			window.addEventListener('resize', function () {
				clearTimeout(resizeTimer);
				resizeTimer = setTimeout(syncIconPlacement, 150);
			});

			// Re-sync exactly when FiboSearch toggles the layout class on the
			// search wrapp (covers its own re-inits, not just resize).
			if (typeof MutationObserver !== 'undefined') {
				var syncTimer;
				var observer = new MutationObserver(function () {
					clearTimeout(syncTimer);
					syncTimer = setTimeout(syncIconPlacement, 0);
				});
				var startObserving = function () {
					var form = document.querySelector('.dgwt-wcas-greenmart-desktop');
					if (form) {
						observer.observe(form, { attributes: true, subtree: true, attributeFilter: ['class'] });
					}
				};
				if (document.readyState !== 'loading') {
					startObserving();
				} else {
					document.addEventListener('DOMContentLoaded', startObserving);
				}
			}
		})();
	</script>

	<script>
		(function ($) {
			if (typeof $ === 'undefined') {
				return;
			}

			// GreenMart shows its "added to cart" confirmation in a Bootstrap modal
			// (#tbay-cart-modal, z-index 1050). When the add happens from FiboSearch's
			// details panel, the search layer (z-index 999999999) is still open, so the
			// modal + its backdrop open BEHIND it and only green button fragments peek
			// out. Lift this one modal (and, while it's open, the backdrop) above the
			// search layer; the body class keeps other theme modals untouched.
			$(document)
				.on('show.bs.modal', '#tbay-cart-modal', function () {
					$('body').addClass('dgwt-wcas-gm-cart-open');
				})
				.on('hidden.bs.modal', '#tbay-cart-modal', function () {
					$('body').removeClass('dgwt-wcas-gm-cart-open');
				});

			// On mobile GreenMart's search icon only slides the native form open, which
			// then still needs a second tap to open FiboSearch's overlay. Replace that
			// toggle so the icon opens the FiboSearch mobile overlay in a single tap.
			$(window).on('load', function () {
				$(document)
					.off('click.greenmart_mobile_search', '.topbar-device-mobile .search-device .show-search')
					.off('click.greenmart_mobile_search', '.topbar-mobile-right .search-device .show-search')
					.on('click.dgwtWcasGreenmart', '.search-device .show-search', function (e) {
						var $trigger = $(this).closest('.search-device').find('.js-dgwt-wcas-enable-mobile-form');
						if ($trigger.length > 0) {
							e.preventDefault();
							$trigger.eq(0).trigger('click');
						}
					});
			});
		}(window.jQuery));
	</script>

	<style>
		/* Drop the theme's own form chrome (border/background/radius) so only
		   FiboSearch's own search bar is visible - otherwise there is a double
		   frame. Scoped to the forms we actually replaced. */
		.dgwt-wcas-greenmart-desktop,
		.dgwt-wcas-greenmart-mobile {
			border: 0;
			border-radius: 0;
			background: transparent;
			box-shadow: none;
			padding: 0;
		}

		.dgwt-wcas-greenmart-desktop {
			display: block;
			width: 100%;
		}

		.dgwt-wcas-greenmart-desktop .dgwt-wcas-search-wrapp,
		.dgwt-wcas-greenmart-mobile .dgwt-wcas-search-wrapp {
			max-width: 100%;
			width: 100%;
			min-width: 0;
		}

		/* FiboSearch "Icon" search-bar layout (Settings -> Search bar layout ->
		   Icon): only a magnifier shows and expands into the full bar on click.
		   The theme's centred search column would strand the lone icon in the
		   middle, so the script above moves it into the right-hand account
		   cluster (beside Hello/Login + cart) - the conventional spot for a
		   header search icon. Flow it inline there, left of the account and
		   vertically aligned with it (the ~8px lift centres the magnifier on the
		   two-line account block). */
		.dgwt-wcas-greenmart-desktop.dgwt-wcas-greenmart-icon-account {
			position: static;
			display: inline-flex;
			align-items: center;
			height: 48px; /* match the two-line account block so the icon centres on it */
			vertical-align: top;
			width: auto;
			margin: 0 15px 0 0;
		}

		/* Classic "Search bar" layout, header v1/v3/v6/default (the ".search"
		   column): that column sits LEFT of the header's centre (logo col-md-2 is
		   narrower than the account col-md-5), so the bar looks off-centre.
		   Neutralise the column's position so ".header-inner" becomes the
		   containing block, then absolutely-centre the bar against the whole
		   header row. Scoped to ".search" so other header layouts (v2 totop,
		   v4/v5/v8 box-search) keep their own search placement and width. Only
		   while the search is a bar - when it is an icon it carries
		   .dgwt-wcas-greenmart-icon-account and is handled above. Width tracks the
		   theme's native bar (~40%, capped). NOTE: no CSS transform for the
		   centring - a transform shifts FiboSearch's dropdown-positioning origin
		   and the suggestions panel ends up mis-placed. */
		.header-inner:has(.search .dgwt-wcas-greenmart-desktop:not(.dgwt-wcas-greenmart-icon-account)) {
			position: relative;
		}

		.header-inner .search:has(.dgwt-wcas-greenmart-desktop:not(.dgwt-wcas-greenmart-icon-account)) {
			position: static;
		}

		.header-inner .search .dgwt-wcas-greenmart-desktop:not(.dgwt-wcas-greenmart-icon-account) {
			position: absolute;
			left: 0;
			right: 0;
			top: 0;
			bottom: 0;
			margin: 0 auto; /* centre horizontally regardless of the capped width */
			width: 40%;
			max-width: 470px;
			display: flex;
			align-items: center; /* centre the bar vertically in the header row */
		}

		/* The theme's preloader/result containers belong to its own live search. */
		.dgwt-wcas-greenmart-desktop .tbay-preloader,
		.dgwt-wcas-greenmart-desktop .tbay-search-result,
		.dgwt-wcas-greenmart-mobile .tbay-preloader,
		.dgwt-wcas-greenmart-mobile .tbay-search-result {
			display: none !important;
		}

		/* Lift the theme's "added to cart" modal above FiboSearch's search layer
		   (z-index 999999999) so it doesn't open behind the open search panel.
		   The backdrop is raised only while this modal is open (body class) so
		   other theme modals keep their normal stacking. */
		#tbay-cart-modal {
			z-index: 1000000050 !important;
		}

		body.dgwt-wcas-gm-cart-open .modal-backdrop {
			z-index: 1000000040 !important;
		}

		/* We force WooCommerce's default quantity template in the details panel
		   (GreenMart's own stepper renders badly in that narrow column). But the
		   theme still styles ".quantity input.qty" globally with
		   "width:30px!important; border:0!important; float:right" and caps
		   ".quantity" width - which collapses the plain input into an
		   empty-looking borderless sliver. Re-style it as a normal number field,
		   scoped to the panel so the real product page/cart keep the theme stepper. */
		.dgwt-wcas-pd-addtc .quantity {
			width: auto !important;
			max-width: none !important;
			min-width: 0 !important;
			margin: 0 10px 0 0 !important;
			padding: 0 !important;
			border: 0 !important;
			background: transparent !important;
			overflow: visible;
			display: inline-flex;
			align-items: center;
		}

		/* Match the theme's "Add to cart" button next to it (square corners,
		   same 1px border, same 41px height) so the pair looks consistent. */
		.dgwt-wcas-pd-addtc .dgwt-wcas-pd-addtc-form .quantity input.qty {
			float: none !important;
			width: 56px !important;
			min-width: 56px !important;
			height: 41px !important;
			padding: 0 8px !important;
			border: 1px solid rgba(0, 0, 0, 0.1) !important;
			border-radius: 0 !important;
			background: #fff !important;
			box-shadow: none !important;
			text-align: center;
			line-height: 39px;
			-moz-appearance: textfield;
		}
	</style>
		<?php
	}
);
