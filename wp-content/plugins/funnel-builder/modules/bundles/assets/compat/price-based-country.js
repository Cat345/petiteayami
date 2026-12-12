/**
 * Price Based on Country "Caching support": hand a swapped-in bundle widget its behaviour.
 *
 * PBoC replaces each refresh area's markup for the visitor's pricing zone with
 * `innerHTML`, then fires `wc_price_based_country:refresh_areas`.
 *
 * The widget it removed leaves the document still bound, and its add-to-cart
 * hook on the form outside the area keeps answering with the old selection, so
 * every widget leaving an area is released. The new markup is then wired by a
 * rescan of the whole document, since the form it drives sits outside the area.
 *
 * The cached page also carries the body flags of whoever warmed it, and one of
 * them hides the product's own quantity and variation pickers. A flag no widget
 * left on the page still asks for is taken off, or a visitor the bundle is not
 * for could not buy the product alone.
 */
(function () {
	"use strict";

	var AREA = '.wc-price-based-country-refresh-area[data-area="wffn_bundle"]';
	var FLAGS = "[data-wffn-bundles-flags]";
	var dropped = {};

	function flagsOf(el) {
		return String(el.getAttribute("data-wffn-bundles-flags") || "").split(/\s+/).filter(Boolean);
	}

	function release(node) {
		var F = window.wffnBundlesSkins;
		if (!node || node.nodeType !== 1) {
			return;
		}
		var hosts = node.matches(FLAGS) ? [node] : [];
		Array.prototype.push.apply(hosts, node.querySelectorAll(FLAGS));
		hosts.forEach(function (host) {
			flagsOf(host).forEach(function (flag) {
				dropped[flag] = true;
			});
		});
		if (!F || !F.detachBehavior) {
			return;
		}
		// detachBehavior() looks below its root, so the removed node gets a parent of its own.
		var holder = document.createElement("div");
		holder.appendChild(node);
		F.detachBehavior(holder);
	}

	function handle(records) {
		records.forEach(function (record) {
			Array.prototype.forEach.call(record.removedNodes, release);
		});
	}

	function clearDroppedFlags() {
		var kept = {};
		document.querySelectorAll(FLAGS).forEach(function (host) {
			flagsOf(host).forEach(function (flag) {
				kept[flag] = true;
			});
		});
		Object.keys(dropped).forEach(function (flag) {
			if (!kept[flag] && document.body) {
				document.body.classList.remove(flag);
			}
		});
		dropped = {};
	}

	var observer = new MutationObserver(handle);
	document.querySelectorAll(AREA).forEach(function (area) {
		observer.observe(area, { childList: true });
	});

	document.addEventListener("wc_price_based_country:refresh_areas", function () {
		if (!document.querySelector(AREA + ".refreshed")) {
			return;
		}
		// The swap and this event share a task, so the removals are still queued.
		handle(observer.takeRecords());
		clearDroppedFlags();
		document.dispatchEvent(new CustomEvent("wffn-bundles:rescan", { detail: { root: document } }));
	});
})();
