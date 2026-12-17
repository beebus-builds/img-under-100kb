/* ============ Under 100KB — landing page scripts ============ */
(function () {
  'use strict';

  var reduceMotion = window.matchMedia &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* ---------- Footer year ---------- */
  var yearEl = document.getElementById('year');
  if (yearEl) yearEl.textContent = new Date().getFullYear();

  /* ---------- Mobile nav ---------- */
  var toggle = document.getElementById('navToggle');
  var links = document.getElementById('navLinks');
  if (toggle && links) {
    toggle.addEventListener('click', function () {
      var open = links.classList.toggle('open');
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    links.querySelectorAll('a').forEach(function (a) {
      a.addEventListener('click', function () {
        links.classList.remove('open');
        toggle.setAttribute('aria-expanded', 'false');
      });
    });
  }

  /* ---------- Copy-to-clipboard buttons ---------- */
  Array.prototype.slice.call(document.querySelectorAll('.copy-btn')).forEach(function (btn) {
    btn.addEventListener('click', function () {
      var text = btn.getAttribute('data-copy') || '';
      var label = btn.querySelector('span');
      var original = label ? label.textContent : 'Copy';

      function showCopied() {
        if (label) label.textContent = 'Copied!';
        btn.classList.add('copied');
        window.setTimeout(function () {
          if (label) label.textContent = original;
          btn.classList.remove('copied');
        }, 1800);
      }

      function fallbackCopy() {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); showCopied(); } catch (e) { /* noop */ }
        document.body.removeChild(ta);
      }

      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(showCopied).catch(fallbackCopy);
      } else {
        fallbackCopy();
      }
    });
  });

  /* ---------- Scroll reveal ---------- */
  var revealEls = Array.prototype.slice.call(document.querySelectorAll('.reveal'));
  if (reduceMotion || !('IntersectionObserver' in window)) {
    revealEls.forEach(function (el) { el.classList.add('visible'); });
  } else {
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (entry.isIntersecting) {
          entry.target.classList.add('visible');
          io.unobserve(entry.target);
        }
      });
    }, { threshold: 0.12, rootMargin: '0px 0px -40px 0px' });
    revealEls.forEach(function (el) { io.observe(el); });
  }

  /* ---------- Scrollspy (active nav link) ---------- */
  var navAnchors = Array.prototype.slice.call(document.querySelectorAll('.nav-links a[href^="#"]'));
  var sections = navAnchors
    .map(function (a) { return document.querySelector(a.getAttribute('href')); })
    .filter(Boolean);
  if (sections.length && 'IntersectionObserver' in window) {
    var spy = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        var id = '#' + entry.target.id;
        navAnchors.forEach(function (a) {
          a.classList.toggle('active', a.getAttribute('href') === id);
        });
      });
    }, { rootMargin: '-45% 0px -50% 0px', threshold: 0 });
    sections.forEach(function (s) { spy.observe(s); });
  }

  /* ---------- Hero "scan" animation ---------- */
  var rows = Array.prototype.slice.call(document.querySelectorAll('.scan-row'));
  var bar = document.getElementById('scanBar');
  var savedEl = document.getElementById('scanSaved');
  if (!rows.length) return;

  function fmt(kb) {
    if (kb >= 1024) return (kb / 1024).toFixed(1) + '\u00A0MB';
    return Math.round(kb) + '\u00A0KB';
  }

  var completed = 0;
  var totalSaved = 0;

  function finalizeRow(row, before, after) {
    var target = row.querySelector('b');
    if (target) target.textContent = fmt(after);
    row.classList.add('done');
    completed++;
    totalSaved += (before - after);
    if (bar) bar.style.width = (completed / rows.length * 100) + '%';
    if (savedEl) savedEl.textContent = '\u2212' + fmt(totalSaved) + ' saved';
  }

  // Reduced motion: show the end state immediately.
  if (reduceMotion) {
    rows.forEach(function (row) {
      row.classList.add('in');
      finalizeRow(row, parseFloat(row.dataset.before), parseFloat(row.dataset.after));
    });
    return;
  }

  // Reveal rows one by one.
  rows.forEach(function (row, i) {
    setTimeout(function () { row.classList.add('in'); }, 350 + i * 140);
  });

  function animateRow(row, delay) {
    var before = parseFloat(row.dataset.before);
    var after = parseFloat(row.dataset.after);
    var target = row.querySelector('b');
    var dur = 900;
    var start = performance.now() + delay;

    function tick(now) {
      var t = Math.min(1, Math.max(0, (now - start) / dur));
      var eased = 1 - Math.pow(1 - t, 3); // ease-out cubic
      if (target) target.textContent = fmt(before + (after - before) * eased);
      if (t < 1) {
        requestAnimationFrame(tick);
      } else {
        finalizeRow(row, before, after);
      }
    }
    requestAnimationFrame(tick);
  }

  // Kick off the compression countdown once rows are visible.
  setTimeout(function () {
    rows.forEach(function (row, i) { animateRow(row, i * 180); });
  }, 350 + rows.length * 140 + 250);
})();