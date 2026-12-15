document.querySelectorAll('[data-external-login]').forEach((module) => {
  if (module.dataset.externalLoginReady) return;

  const selector = module.querySelector('[data-external-login-selector]');
  const fallback = module.querySelector('[data-external-login-fallback]');
  const select = selector.querySelector('select');
  const button = selector.querySelector('button');

  button.addEventListener('click', () => {
    if (select.value) {
      window.location.href = select.value;
    }
  });
  module.dataset.externalLoginReady = 'true';
  fallback.hidden = true;
  selector.hidden = false;
});
