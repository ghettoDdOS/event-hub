document.addEventListener("input", (event) => {
  const input = event.target;
  if (!(input instanceof HTMLInputElement)) return;
  const control = input.closest("[data-eventhub-time]");
  if (!control || !/\[(LOCAL|OFFSET)\]$/.test(input.name)) return;
  const edit = control.querySelector('input[type="checkbox"]');
  if (edit) edit.checked = true;
});
