(function () {
  'use strict';

  var header = document.getElementById('site-header');
  var toggle = document.getElementById('am-mobile-toggle');
  var drawer = document.getElementById('am-mobile-drawer');
  var backToTop = document.getElementById('am-back-to-top');

  function onScroll() {
    var y = window.scrollY || window.pageYOffset;
    if (header) {
      header.classList.toggle('is-scrolled', y > 24);
    }
    if (backToTop) {
      backToTop.hidden = y < 280;
    }
  }

  window.addEventListener('scroll', onScroll, { passive: true });
  onScroll();

  if (toggle && drawer) {
    toggle.addEventListener('click', function () {
      var expanded = toggle.getAttribute('aria-expanded') === 'true';
      toggle.setAttribute('aria-expanded', String(!expanded));
      drawer.hidden = expanded;
    });

    drawer.querySelectorAll('a').forEach(function (link) {
      link.addEventListener('click', function () {
        toggle.setAttribute('aria-expanded', 'false');
        drawer.hidden = true;
      });
    });

    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape' && !drawer.hidden) {
        toggle.setAttribute('aria-expanded', 'false');
        drawer.hidden = true;
        toggle.focus();
      }
    });
  }
})();
