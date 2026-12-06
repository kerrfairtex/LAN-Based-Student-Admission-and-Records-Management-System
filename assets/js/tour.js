/*
 * Short guided tours. No dependencies, works offline.
 *
 * Mark the elements of a tour:
 *   <div data-tour="NAME" data-tour-step="1"
 *        data-tour-title="Title" data-tour-text="Explanation">
 * and a button that starts it:
 *   <button type="button" data-tour-start="NAME">Take the tour</button>
 *
 * Keys: Right/Left arrows = next/back, Escape = close.
 */
(function () {
  'use strict';

  var active = null;

  function start(name, opener) {
    if (active) active.end();

    var steps = Array.prototype.slice
      .call(document.querySelectorAll('[data-tour="' + name + '"]'))
      .filter(function (el) { return el.getClientRects().length > 0; })
      .sort(function (a, b) { return Number(a.dataset.tourStep) - Number(b.dataset.tourStep); });
    if (!steps.length) return;

    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var index = 0;
    var target = null;

    var box = document.createElement('div');
    box.className = 'tour-box';
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-labelledby', 'tour-title');
    box.setAttribute('aria-describedby', 'tour-text');
    box.innerHTML =
      '<button type="button" class="tour-close" aria-label="Close tour">&times;</button>' +
      '<p class="tour-count" aria-live="polite"></p>' +
      '<h4 class="tour-title" id="tour-title"></h4>' +
      '<p class="tour-text" id="tour-text"></p>' +
      '<div class="tour-actions">' +
      '<button type="button" class="btn btn-sm btn-outline-light tour-back">Back</button>' +
      '<button type="button" class="btn btn-sm btn-primary tour-next">Next</button>' +
      '</div>';
    document.body.appendChild(box);

    var countEl = box.querySelector('.tour-count');
    var titleEl = box.querySelector('.tour-title');
    var textEl = box.querySelector('.tour-text');
    var backBtn = box.querySelector('.tour-back');
    var nextBtn = box.querySelector('.tour-next');

    function place() {
      if (!target) return;
      var r = target.getBoundingClientRect();
      var gap = 12;
      var w = box.offsetWidth;
      var h = box.offsetHeight;
      var vw = document.documentElement.clientWidth;
      var vh = window.innerHeight;
      var top = r.bottom + gap;
      if (top + h > vh && r.top - gap - h >= 0) top = r.top - gap - h; // flip above
      top = Math.max(gap, Math.min(top, vh - h - gap));
      var left = Math.max(gap, Math.min(r.left, vw - w - gap));
      box.style.top = (top + window.scrollY) + 'px';
      box.style.left = (left + window.scrollX) + 'px';
    }

    function show(i) {
      if (target) target.classList.remove('tour-target');
      index = i;
      target = steps[i];
      target.classList.add('tour-target');
      countEl.textContent = 'Step ' + (i + 1) + ' of ' + steps.length;
      titleEl.textContent = target.dataset.tourTitle || '';
      textEl.textContent = target.dataset.tourText || '';
      backBtn.disabled = i === 0;
      nextBtn.textContent = i === steps.length - 1 ? 'Done' : 'Next';
      target.scrollIntoView({ block: 'center', behavior: reduceMotion ? 'auto' : 'smooth' });
      place();
      window.setTimeout(place, reduceMotion ? 0 : 350); // after the scroll settles
      nextBtn.focus();
    }

    function next() { if (index < steps.length - 1) show(index + 1); else end(); }
    function back() { if (index > 0) show(index - 1); }

    function onKey(e) {
      if (e.key === 'Escape') { e.preventDefault(); end(); }
      else if (e.key === 'ArrowRight') { e.preventDefault(); next(); }
      else if (e.key === 'ArrowLeft') { e.preventDefault(); back(); }
    }

    function end() {
      if (target) target.classList.remove('tour-target');
      document.removeEventListener('keydown', onKey);
      window.removeEventListener('resize', place);
      window.removeEventListener('scroll', place);
      box.remove();
      active = null;
      if (opener && typeof opener.focus === 'function') opener.focus();
    }

    nextBtn.addEventListener('click', next);
    backBtn.addEventListener('click', back);
    box.querySelector('.tour-close').addEventListener('click', end);
    document.addEventListener('keydown', onKey);
    window.addEventListener('resize', place);
    window.addEventListener('scroll', place, { passive: true });

    active = { end: end };
    show(0);
  }

  document.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('[data-tour-start]') : null;
    if (btn) {
      e.preventDefault();
      start(btn.getAttribute('data-tour-start'), btn);
    }
  });
})();
