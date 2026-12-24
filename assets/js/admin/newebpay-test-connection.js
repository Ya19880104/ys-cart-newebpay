(function () {
  function ready(fn) {
    if (document.readyState !== 'loading') {
      fn();
      return;
    }
    document.addEventListener('DOMContentLoaded', fn);
  }

  var FAILED = '沒有檢查完成，請重新整理頁面再試一次。';

  ready(function () {
    var button = document.getElementById('ys-newebpay-test-connection');
    var result = document.getElementById('ys-newebpay-test-result');
    if (!button || !result || !window.ysNewebpayTestConnection) {
      return;
    }

    button.addEventListener('click', function () {
      button.disabled = true;
      result.textContent = '檢查中…';

      fetch(window.ysNewebpayTestConnection.endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-WP-Nonce': window.ysNewebpayTestConnection.nonce
        },
        body: '{}'
      })
        .then(function (response) {
          return response.json().then(function (data) {
            return { data: data };
          });
        })
        .then(function (payload) {
          result.textContent = payload.data && payload.data.message ? payload.data.message : FAILED;
        })
        .catch(function () {
          result.textContent = FAILED;
        })
        .finally(function () {
          button.disabled = false;
        });
    });
  });
}());
