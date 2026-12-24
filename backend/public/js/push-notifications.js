// Opt-in web push: asks permission, subscribes this device, and saves
// the subscription so booking/reminder notifications reach it.
(function () {
  var panel = document.querySelector('[data-push-panel]');
  if (!panel) return;
  var button = panel.querySelector('[data-push-button]');
  var status = panel.querySelector('[data-push-status]');
  var publicKey = panel.dataset.vapidPublicKey;
  if (!publicKey || !('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
    panel.hidden = true;
    return;
  }
  function keyBytes(base64) {
    var padding = '='.repeat((4 - base64.length % 4) % 4);
    var raw = atob((base64 + padding).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from(raw, function (c) { return c.charCodeAt(0); });
  }
  function send(method, subscription) {
    return fetch(panel.dataset.endpoint, {
      method: method,
      headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': panel.dataset.csrf },
      body: JSON.stringify(subscription.toJSON())
    });
  }
  function render(subscribed) {
    button.textContent = subscribed ? panel.dataset.offLabel : panel.dataset.onLabel;
    status.textContent = subscribed ? panel.dataset.onText : '';
  }
  navigator.serviceWorker.ready.then(function (registration) {
    return registration.pushManager.getSubscription().then(function (subscription) {
      render(!!subscription);
      button.addEventListener('click', function () {
        button.disabled = true;
        var done = function () { button.disabled = false; };
        if (subscription) {
          send('DELETE', subscription)
            .then(function () { return subscription.unsubscribe(); })
            .then(function () { subscription = null; render(false); })
            .catch(function () {})
            .finally(done);
          return;
        }
        Notification.requestPermission().then(function (permission) {
          if (permission !== 'granted') { status.textContent = panel.dataset.deniedText; done(); return; }
          registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(publicKey) })
            .then(function (sub) { subscription = sub; return send('POST', sub); })
            .then(function () { render(true); })
            .catch(function () { status.textContent = panel.dataset.deniedText; })
            .finally(done);
        });
      });
    });
  }).catch(function () { panel.hidden = true; });
})();
