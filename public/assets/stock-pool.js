const stockCheckboxSelector = 'input[form="stock-bulk-form"][name="codes[]"]';

function updateStockSelection() {
  const form = document.getElementById('stock-bulk-form');
  const all = document.getElementById('stock-select-all');
  if (!form || !all) return;
  const checkboxes = document.querySelectorAll(stockCheckboxSelector);
  const selected = document.querySelectorAll(`${stockCheckboxSelector}:checked`).length;
  all.disabled = checkboxes.length === 0;
  all.checked = selected > 0 && selected === checkboxes.length;
  all.indeterminate = selected > 0 && selected < checkboxes.length;
  form.querySelectorAll('button[name="enabled"]').forEach((button) => { button.disabled = selected === 0; });
  const count = form.querySelector('[data-stock-count]');
  count.hidden = false;
  count.value = `已选 ${selected} 只`;
}

document.addEventListener('change', (event) => {
  const field = event.target;
  if (field.id === 'stock-select-all') {
    document.querySelectorAll(stockCheckboxSelector).forEach((checkbox) => { checkbox.checked = field.checked; });
  } else if (!field.matches(stockCheckboxSelector)) {
    return;
  }
  updateStockSelection();
});
window.addEventListener('pageshow', updateStockSelection);
updateStockSelection();
