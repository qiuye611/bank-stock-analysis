const stockBulkForm = document.getElementById('stock-bulk-form');
const stockSelectAll = document.getElementById('stock-select-all');
const stockCheckboxes = Array.from(document.querySelectorAll('input[form="stock-bulk-form"][name="codes[]"]'));
const stockBulkButtons = stockBulkForm.querySelectorAll('button[name="enabled"]');
const stockSelectedCount = stockBulkForm.querySelector('[data-stock-count]');

function updateStockSelection() {
  const selected = stockCheckboxes.filter((checkbox) => checkbox.checked).length;
  stockSelectAll.checked = selected > 0 && selected === stockCheckboxes.length;
  stockSelectAll.indeterminate = selected > 0 && selected < stockCheckboxes.length;
  stockBulkButtons.forEach((button) => { button.disabled = selected === 0; });
  stockSelectedCount.value = `已选 ${selected} 只`;
}

stockSelectAll.disabled = stockCheckboxes.length === 0;
stockSelectAll.addEventListener('change', () => {
  stockCheckboxes.forEach((checkbox) => { checkbox.checked = stockSelectAll.checked; });
  updateStockSelection();
});
stockCheckboxes.forEach((checkbox) => checkbox.addEventListener('change', updateStockSelection));
stockSelectedCount.hidden = false;
updateStockSelection();
window.addEventListener('pageshow', updateStockSelection);
