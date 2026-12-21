// Admin pages: confirm dangerous actions, and show the live price on the "New subscription" form.
// A separate file because the Content-Security-Policy blocks inline scripts.
(() => {
  document.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      if (!window.confirm(form.dataset.confirm)) {
        event.preventDefault();
      }
    });
  });

  // Header store picker: show the chosen store straight away.
  document.querySelectorAll('select[data-autosubmit]').forEach((select) => {
    select.addEventListener('change', () => select.form.submit());
  });

  const form = document.getElementById('new-sub');
  if (!form) {
    return;
  }
  const plan = document.getElementById('plan');
  const summary = document.getElementById('summary');
  const money = (paise) => '₹' + (paise / 100).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  function update() {
    let total = 0;
    let packs = 0;
    form.querySelectorAll('input.qty').forEach((input) => {
      const qty = Math.max(0, Math.min(99, parseInt(input.value, 10) || 0));
      total += qty * Number(input.dataset.price);
      packs += qty;
    });
    if (!packs) {
      summary.textContent = 'Choose at least one product.';
      return;
    }
    const option = plan.options[plan.selectedIndex];
    const months = Number(option.value);
    const discount = Number(option.dataset.discount);
    const monthly = Math.round(total * (100 - discount) / 100);
    summary.textContent = packs + (packs === 1 ? ' pack' : ' packs') + ': ' + money(total) + ' − ' + discount + '% = '
      + money(monthly) + ' a month for ' + months + ' months (' + money(monthly * months) + ' in total).';
  }

  form.addEventListener('input', update);
  form.addEventListener('change', update);
  update();
})();
