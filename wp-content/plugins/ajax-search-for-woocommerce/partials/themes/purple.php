<?php
// Exit if accessed directly
if ( ! defined( 'DGWT_WCAS_FILE' ) ) {
	exit;
}

// Purple is a block (FSE) theme. Its header has two native product searches,
// both core/search blocks using the "woocommerce/product-search" namespace:
// - a desktop one (button-only magnifier, hidden at 782px and below via Purple's
// wp-block-hidden-mobile/-tablet classes), from the purple/hidden-header-search pattern;
// - a full-width one inside the hamburger overlay (parts/purple-navigation-overlay.html),
// shown at 782px and below.
// There is no PHP hook to swap an FSE-rendered block in place, so - like the
// other JS-based theme integrations - we render FiboSearch hidden in the footer
// and move it into each search slot with JS. The slots are scoped to <header> so
// the search-results template's own search form is left untouched.

// Hide the native header searches until the footer script swaps FiboSearch in, so
// the native magnifier doesn't flash before being replaced. visibility:hidden keeps
// the slot's space (no layout shift) and the <noscript> fallback leaves the native
// search usable when JS is off.
add_action(
	'wp_head',
	function () {
		?>
	<style>
		header .wp-block-search:not(.dgwt-wcas-purple-desktop):not(.dgwt-wcas-purple-mobile) {
			visibility: hidden;
		}
	</style>
	<noscript>
		<style>
			header .wp-block-search:not(.dgwt-wcas-purple-desktop):not(.dgwt-wcas-purple-mobile) {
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
		// Render two FiboSearch forms hidden, then move each into its header slot.
		// Both honour the global "Layout" setting (bar / icon / flexible) - no
		// layout attribute is forced here. The desktop slot is only ever visible
		// above 782px and the overlay slot only below it, and the integration
		// forces FiboSearch's layout breakpoint to that same 782px (see
		// ThemesCompatibility), so the flexible layouts resolve to the right
		// variant in each slot: e.g. "Icon on mobile, bar on desktop" shows a bar
		// in the header and an icon in the hamburger.
		echo '<div id="wcas-purple-desktop" style="display: none;">' . do_shortcode( '[fibosearch]' ) . '</div>';
		echo '<div id="wcas-purple-mobile" style="display: none;">' . do_shortcode( '[fibosearch]' ) . '</div>';
		?>
	<script>
		(function () {
			function run() {
				var desktopHolder = document.querySelector('#wcas-purple-desktop');
				var mobileHolder  = document.querySelector('#wcas-purple-mobile');
				var desktopNode   = desktopHolder ? desktopHolder.querySelector('.dgwt-wcas-search-wrapp') : null;
				var mobileNode    = mobileHolder ? mobileHolder.querySelector('.dgwt-wcas-search-wrapp') : null;

				// Replace each native core/search form in the header. The one inside the
				// Navigation block is the hamburger-overlay (mobile) search; the other is
				// the desktop header search, which carries Purple's wp-block-hidden-mobile/
				// -tablet classes - we copy those onto the replacement so it keeps hiding
				// below 782px. We move the already-rendered FiboSearch node into a <div>
				// wrapper (not into the native <form>) so we never nest two forms.
				document.querySelectorAll('header .wp-block-search').forEach(function (form) {
					var inNav = !!form.closest('.wp-block-navigation');
					var node  = inNav ? mobileNode : desktopNode;
					if (!node) {
						return;
					}

					// Keep the native form's layout/visibility utility classes
					// (wp-block-hidden-*, wp-container-*); drop the wp-block-search* ones.
					var kept = form.className.split(/\s+/).filter(function (cls) {
						return cls && cls.indexOf('wp-block-search') !== 0;
					});
					kept.push('dgwt-wcas-purple');
					kept.push(inNav ? 'dgwt-wcas-purple-mobile' : 'dgwt-wcas-purple-desktop');

					var wrap = document.createElement('div');
					wrap.className = kept.join(' ');
					wrap.appendChild(node);
					form.replaceWith(wrap);

					if (inNav) {
						mobileNode = null;
					} else {
						desktopNode = null;
					}
				});

				if (desktopHolder) {
					desktopHolder.remove();
				}
				if (mobileHolder) {
					mobileHolder.remove();
				}
			}

			if (document.readyState !== 'loading') {
				run();
			} else {
				document.addEventListener('DOMContentLoaded', run);
			}
		})();
	</script>
	<style>
		/* The replacement wrappers inherit Purple's wp-block-hidden-* classes, so
		   the desktop search keeps hiding below 782px and the overlay search only
		   shows in the hamburger. Let the overlay bar fill its width. */
		.dgwt-wcas-purple {
			display: block;
		}

		.dgwt-wcas-purple-mobile {
			width: 100%;
		}

		.dgwt-wcas-purple-mobile .dgwt-wcas-search-wrapp {
			max-width: 100%;
			width: 100%;
			min-width: 0;
		}
	</style>
		<?php
	}
);
