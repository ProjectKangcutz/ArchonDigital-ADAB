(function () {
  'use strict';

  var toastBox = document.getElementById('am-toast-box');
  var toastMsg = document.getElementById('am-toast-message');
  var toastTimer = null;

  window.archonShowToast = function (msg) {
    if (!toastBox || !toastMsg) {
      return;
    }
    toastMsg.textContent = msg;
    toastBox.hidden = false;
    if (toastTimer) {
      window.clearTimeout(toastTimer);
    }
    toastTimer = window.setTimeout(function () {
      toastBox.hidden = true;
    }, 2800);
  };

  // Testimonial carousel controls.
  var cards = document.querySelectorAll('[data-testimonial-card]');
  var dots = document.querySelectorAll('[data-am-carousel-dot]');
  var activeSlide = 0;

  function setSlide(idx) {
    if (!cards.length) {
      return;
    }
    activeSlide = (idx + cards.length) % cards.length;
    cards.forEach(function (card, i) {
      card.classList.toggle('is-active', i === activeSlide);
    });
    dots.forEach(function (dot, i) {
      var active = i === activeSlide;
      dot.classList.toggle('is-active', active);
      dot.setAttribute('aria-selected', active ? 'true' : 'false');
    });
  }

  var prevBtn = document.querySelector('[data-am-carousel-prev]');
  var nextBtn = document.querySelector('[data-am-carousel-next]');

  if (prevBtn) {
    prevBtn.addEventListener('click', function () {
      setSlide(activeSlide - 1);
    });
  }
  if (nextBtn) {
    nextBtn.addEventListener('click', function () {
      setSlide(activeSlide + 1);
    });
  }
  dots.forEach(function (dot) {
    dot.addEventListener('click', function () {
      var idx = parseInt(dot.getAttribute('data-am-carousel-dot') || '0', 10);
      setSlide(idx);
    });
  });
})();
