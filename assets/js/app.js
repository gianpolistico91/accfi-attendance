(function () {
  var scrollKey = 'accfi-attendance-scroll';
  try {
    var savedMember = sessionStorage.getItem(scrollKey);
    if (savedMember) {
      sessionStorage.removeItem(scrollKey);
      var row = document.getElementById('member-' + savedMember);
      if (row) {
        document.documentElement.style.scrollBehavior = 'auto';
        row.scrollIntoView({ block: 'center' });
      }
    }
  } catch (err) {}

  document.querySelectorAll('form[data-keep-scroll]').forEach(function (form) {
    form.addEventListener('submit', function () {
      try {
        sessionStorage.setItem(scrollKey, form.getAttribute('data-keep-scroll') || '');
      } catch (err) {}
    });
  });

  var toggle = document.querySelector('[data-nav-toggle]');
  var close = document.querySelector('[data-nav-close]');
  if (toggle) {
    toggle.addEventListener('click', function () {
      document.body.classList.toggle('nav-open');
    });
  }
  if (close) {
    close.addEventListener('click', function () {
      document.body.classList.remove('nav-open');
    });
  }

  document.querySelectorAll('form[data-once]').forEach(function (form) {
    form.addEventListener('submit', function () {
      window.setTimeout(function () {
        form.querySelectorAll('button[type="submit"]').forEach(function (button) {
          button.disabled = true;
        });
      }, 0);
    });
  });

  var filter = document.querySelector('[data-roll-filter]');
  var groupFilter = 'all';
  var applyList = function () {
    var query = filter ? filter.value.trim().toLowerCase() : '';
    var shown = 0;
    document.querySelectorAll('[data-name]').forEach(function (row) {
      var nameOk = row.getAttribute('data-name').toLowerCase().indexOf(query) !== -1;
      var groupOk = groupFilter === 'all' || row.getAttribute('data-group') === groupFilter;
      var match = nameOk && groupOk;
      row.hidden = !match;
      if (match) shown += 1;
    });
    document.querySelectorAll('[data-group-block]').forEach(function (block) {
      block.hidden = block.querySelectorAll('[data-name]:not([hidden])').length === 0;
    });
    var empty = document.querySelector('[data-filter-empty]');
    if (empty) empty.hidden = shown !== 0;
  };
  if (filter) {
    filter.addEventListener('input', applyList);
  }
  var groupSelect = document.querySelector('[data-group-filter]');
  if (groupSelect) {
    groupSelect.addEventListener('change', function () {
      groupFilter = groupSelect.value || 'all';
      applyList();
    });
  }

  if (document.body.getAttribute('data-print') === 'auto') {
    window.addEventListener('load', function () {
      window.print();
    });
  }
})();
