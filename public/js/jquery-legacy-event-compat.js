/**
 * Minimal jQuery 4 shims for legacy plugins (e.g. jquery.nicescroll)
 * that still call removed .bind / .unbind / .delegate / .undelegate.
 */
(function ($) {
  if (!$ || !$.fn) return;
  if (typeof $.fn.bind !== 'function') {
    $.fn.bind = $.fn.on;
  }
  if (typeof $.fn.unbind !== 'function') {
    $.fn.unbind = $.fn.off;
  }
  if (typeof $.fn.delegate !== 'function') {
    $.fn.delegate = function (selector, types, fn) {
      return this.on(types, selector, fn);
    };
  }
  if (typeof $.fn.undelegate !== 'function') {
    $.fn.undelegate = function (selector, types, fn) {
      return this.off(types, selector, fn);
    };
  }
})(typeof jQuery !== 'undefined' ? jQuery : null);
