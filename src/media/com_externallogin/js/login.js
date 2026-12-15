// Server selector for the site and administrator login modules. It replaces the inline click
// handlers a strict Content-Security-Policy blocks (#328). Without it the module's plain links
// stay visible, so login still works when this script cannot load.
document.querySelectorAll('[data-external-login]').forEach((module) => {
  const selector = module.querySelector('[data-external-login-selector]');
  const fallback = module.querySelector('[data-external-login-fallback]');
  const select = selector?.querySelector('select');
  const button = selector?.querySelector('button');

  if (!select || !button || !fallback) {
    return;
  }

  button.addEventListener('click', () => {
    if (select.value) {
      window.location.href = select.value;
    }
  });
  fallback.hidden = true;
  selector.hidden = false;
});
