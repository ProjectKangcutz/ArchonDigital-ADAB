(function () {
  'use strict';

  var demoCount = 0;
  var badge = document.getElementById('am-cart-badge');

  function popBadge(count) {
    if (!badge) {
      return;
    }
    badge.textContent = String(count);
    badge.classList.remove('badge-pop');
    void badge.offsetWidth;
    badge.classList.add('badge-pop');
  }

  document.querySelectorAll('[data-am-demo-add]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var name = btn.getAttribute('data-am-demo-add') || 'Produk';
      demoCount += 1;
      popBadge(demoCount);

      var original = btn.textContent;
      btn.textContent = 'Ditambahkan ✓';
      window.setTimeout(function () {
        btn.textContent = original;
      }, 1200);

      if (window.archonShowToast) {
        window.archonShowToast(name + ' ditambahkan ke daftar demo.');
      }
    });
  });

  document.querySelectorAll('[data-am-product-info]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var info = btn.getAttribute('data-am-product-info') || '';
      if (window.archonShowToast) {
        window.archonShowToast(info + ' • Tersedia untuk konfirmasi WhatsApp.');
      }
    });
  });

  var demoCartBtn = document.querySelector('[data-am-demo-cart-trigger]');
  if (demoCartBtn) {
    demoCartBtn.addEventListener('click', function () {
      if (window.archonShowToast) {
        var msg =
          demoCount === 0
            ? (window.archonMedikaData && window.archonMedikaData.i18n.emptyCart) || 'Keranjang belanja masih kosong.'
            : 'Terdapat ' + demoCount + ' produk di daftar pesanan demo.';
        window.archonShowToast(msg);
      }
    });
  }

  // Category quick filter when WooCommerce is inactive.
  if (window.archonMedikaData && !window.archonMedikaData.woocommerceActive) {
    document.querySelectorAll('[data-am-category-filter]').forEach(function (link) {
      link.addEventListener('click', function () {
        var cat = link.getAttribute('data-am-category-filter') || '';
        var cards = document.querySelectorAll('[data-product-card]');
        if (!cards.length) {
          return;
        }
        var visible = 0;
        var showAll = cat === 'Produk Kesehatan Lainnya' || cat === '';
        cards.forEach(function (card) {
          var cardCat = card.getAttribute('data-category') || '';
          var match = showAll || cardCat === cat;
          card.hidden = !match;
          if (match) {
            visible += 1;
          }
        });
        var status = document.getElementById('am-product-filter-status');
        if (status) {
          status.textContent = showAll
            ? 'Produk & merek demonstrasi (prototipe)'
            : cat + ' (' + visible + ' produk)';
        }
      });
    });
  }
})();
