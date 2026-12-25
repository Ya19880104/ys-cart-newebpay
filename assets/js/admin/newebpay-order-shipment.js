/* 訂單頁：收件人姓名超過藍新的上限、或電話不是 10 碼時，按「建立物流單」就在按鈕後面寫出原因，不送出。 */
(function () {
  'use strict';

  var data = window.ysNewebpayOrderShipment;
  var refusal = data && typeof data.refusal === 'string' ? data.refusal : '';
  if (!refusal) {
    return;
  }

  var LINE_ID = 'ys-newebpay-shipment-refusal';

  function show(button) {
    var shell = window.ysCartAdmin;
    var line = document.getElementById(LINE_ID);
    if (!line) {
      line = document.createElement('span');
      line.id = LINE_ID;
      line.setAttribute('role', 'alert');
      button.parentNode.insertBefore(line, button.nextSibling);
    }
    line.textContent = refusal;
    if (shell && typeof shell.noticeLine === 'function') {
      shell.noticeLine(line, 'danger');
    } else {
      line.classList.add('ysca-notice-line', 'text-danger-emphasis');
    }
    if (shell && typeof shell.toast === 'function') {
      shell.toast({ message: refusal, type: 'danger' });
    }
  }

  // 在 YS CART 的確認框之前就要攔下，所以掛在 document 的 capture。
  document.addEventListener('click', function (event) {
    var target = event.target;
    var button = target && target.closest ? target.closest('#ys-ec-create-shipment') : null;
    if (!button || button.disabled) {
      return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    show(button);
  }, true);
}());
