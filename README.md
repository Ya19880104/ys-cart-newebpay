# YS CART - NewebPay

Standalone NewebPay provider plugin for YS CART.

Current version: **1.1.6**. Bundled YS Plugin Hub Client: **2.0.12**.

> **多站共用同一組藍新商店代號時，請為每站設定不同的金流編號前綴。**
> 搭配 YS CART 3.0.6 起：送給藍新的商店訂單編號是「金流編號前綴＋訂單編號」，例如前綴 `A1`、訂單編號 `EC20261216001` 送出 `A1EC20261216001`；同一張訂單之後再另送付款時依序加 `S1`、`S2`。前綴在 YS CART 設定的「金流編號前綴」，限 4 碼大寫英文字母或數字，可以留空；已送出的付款仍用原編號接收通知、查詢與退款。組出來的編號超過 30 字時，這一筆改用舊格式 `YS{訂單ID}T{秒}`。
> 各站的訂單編號都是 `EC{日期}{序號}`，共用商店代號卻沒有設定不同前綴時，兩站的號碼會相同，本外掛分不出收到的付款結果屬於哪一站，可能把另一站的付款入帳到本站的同號訂單（付款金額和本站訂單金額不同時，YS CART 不入帳，在該訂單記一筆訂單事件並寫入 CRITICAL 錯誤記錄，需人工核對）。
> 搭配 3.0.6 以前的 YS CART：沒有前綴設定，商店訂單編號固定是 `YS{訂單ID}T{秒}`，不含站別，請每站使用各自的藍新商店代號。

## Features

- NewebPay MPG form-post checkout using AES-256-CBC (`EncryptType=0`).
- Credit card, installment, ATM virtual account, CVS code, barcode, LINE Pay, and Apple Pay gateway variants.
- NotifyURL, ReturnURL, and CustomerURL handlers using YS CART payment lifecycle service.
- ATM, CVS code, and barcode orders keep the issued account or code, bank, and deadline, shown by YS CART on the thank-you page, the member order page, and the payment mail. Barcode orders also get scannable Code 39 barcodes on both pages.
- PayUni-style YS CART admin settings with API, payment, logistics, installment, callback, and log tabs.
- 「金流方式」分頁可以設定 ATM、超商代碼、超商條碼的繳費期限（1～180 天，預設 3 天），以及刷卡交易時間（60～900 秒，留空就是不限制）。範圍照藍新《線上交易─幕前支付技術串接手冊》NDNF-1.1.9 第 29、30 頁。
- 「物流方式」分頁可以設定每一種超商取貨的最高金額（1～20,000 元，預設 20,000）與最高重量（0～100 公斤，0 是不限制；預設 7-ELEVEN 10 公斤，全家、萊爾富、OK mart 5 公斤）。商品小計（折扣前，不含運費）或總重量超過時，結帳頁不列那一種，也不能用它送出訂單；訂閱每一期扣款前也照這個上限，超過時那一期不會扣款。已經成立的訂單重新付款時不再看這個上限。20,000 元是藍新的上限（同手冊的 MPG05008）；重量在藍新的手冊裡沒有規定。
- NewebPay query API wrapper.
- Credit-card close/refund, cancel-authorization, and e-wallet refund wrappers. Credit-card refunds query the trade's `CloseStatus` first: an uncaptured full refund is sent as a cancel-authorization, and a refund is sent only when `CloseStatus` is 3.
- 藍新拒絕退款、或外掛還沒送出就停下來時，畫面寫出原因與下一步，同一句留在訂單紀錄。句子依藍新的回覆代碼（同手冊第 79～82 頁），由 `tests/regression/v1100_credit_refund_route_contract.php` 逐句比對。
- NewebPay official logistics API integration:
  - Store map (`storeMap`) for 7-ELEVEN, FamilyMart, HiLife, and OK mart.
  - Shipment create, shipment number lookup, print label, query, modify, trace, and status notify handlers.
  - C2C store-to-store: 7-ELEVEN, FamilyMart, HiLife, OK mart.
  - B2C bulk warehouse pickup: 7-ELEVEN.
  - YS CART-compatible `cvs_store_*`, shipping-label, tracking, and pipeline storage.
  - 藍新超商物流選門市、建單、列印、查詢的資料格式改成藍新規定的格式；先前選門市會出現 4104。1.1.3 起，七支物流 API 的內層資料、加密與雜湊都照藍新提供的範例程式，由 `tests/regression/v1130_logistics_official_format_behavior.php` 逐支比對。
- Bundled YS Plugin Hub Client for updates from yangsheep.com.tw.

## Requirements

- WordPress with YS CART 3.0.2 or later active (see Compatibility).
- PHP 8.2 or later.
- NewebPay MerchantID, HashKey, and HashIV.

## Compatibility（相容性）

最低 YS CART 版本是 **3.0.2**（只定義在 `YSNewebpayPaymentAttempt::REQUIRES_CORE`）。
外掛主檔只有 `Requires Plugins: ys-cart`，WordPress 不會替你擋版本，請**先把 YS CART 更新到 3.0.2 以上，再更新本外掛**。

YS CART 低於 3.0.2、或缺下表標「決定下限」的介面時，外掛在執行期擋下：

- 藍新付款方式不顯示（`is_available()` 回 false），也不產生付款表單（`process_payment()` 回「藍新金流需要 YS CART 3.0.2 以上版本」並記 error log）。
- 藍新物流不向藍新建單：`preflight()` 擲例外，YS CART 判為送出前拒絕、沒有對外請求；`create_order()` 再守一次，回明確失敗（`provider_failed`）。
- 藍新物流的貨態通知缺 `label_callback_authority()` 時回 200、不寫任何資料，只記 error log。
- 後台顯示管理員通知（付款與物流）。
- 藍新物流方式本身仍會註冊、結帳頁仍選得到；在舊版 YS CART 上選了藍新物流的訂單，建單會被擋下，要另外安排出貨。
- 已經在付款途中的訂單，付款回呼、對帳與退款照常處理。

在「金物流供應商管理」關掉藍新、付款能力或單一付款方式，只代表新訂單選不到；已送出的付款照樣收通知、對帳。藍新與付款能力開著時，七種付款方式都登記在 `YSGatewayRegistry`：單獨關掉的在 YS CART「金流設置」還有那一列、可以再打開，結帳與重新付款選不到，直接送出也不產生付款表單。藍新或付款能力關著、憑證還在時，只登記信用卡、信用卡分期、LINE Pay、Apple Pay，已付款的單可以線上退款。

### 最低版本的依據

YS CART 各 tag 以 `git grep` 核對（「有」＝該 tag 的原始碼裡有這個介面或呼叫形狀）：

| 外掛用到的 YS CART 介面 | v2.69.14 | v3.0.0 | v3.0.1 | v3.0.2 | 用途 |
|---|---|---|---|---|---|
| lifecycle 三入口的付款嘗試守衛參數、filter `ys_ec_repay_attempt_history_keys` | 有 | 有 | 有 | 有 | 付款嘗試綁定 |
| 建單帶授權的 `merchant_trade_no`、`preflight()`、`with_order_serialization()`、`advance_from_carrier_status()` | 有 | 有 | 有 | 有 | 藍新物流 |
| 以 context 陣列呼叫 `cancel_order()`（`YSShippingHandler.php`：v2.69.14～v3.0.1 :2631、v3.0.2 :3061） | 有 | 有 | 有 | 有 | 藍新物流取消；**不是**下限依據 |
| `YSOrderStatusSets::is_paid()`（v3.0.2 `src/Services/Order/YSOrderStatusSets.php` :59） | 無 | 無 | 無 | 有 | 舊付款嘗試的遲到付款帳本判斷是否重複付款（`YSNewebpayPaymentAttempt::record_late_settlement()`）與 `core_ready()`；**決定下限** |
| `YSShippingDispatchAuthority::label_callback_authority()`（v3.0.2 :2855） | 無 | 無 | 無 | 有 | 藍新物流貨態通知只套到現行標籤；**決定下限** |
| `YSEmailManager::send_payment_settlement_admin_notice()` 與範本 `admin_payment_settlement_unresolved`（v3.0.2 `src/Email/YSEmailManager.php` :2215） | 有 | 有 | 有 | 有 | 舊付款嘗試與不認得號碼的已付款要寄店家通知信（`YSNewebpayStoreNotice`；YS CART 3.0.5 起改請 YS CART 寄）；呼叫前檢查類別與方法，沒有時退回 wp_mail 寄純文字信；**不是**下限依據 |

依上表：

- 以 context 陣列呼叫 `cancel_order()` 在 v2.69.14 就有，不決定下限。
- 付款與物流兩側都需要 3.0.2：付款這一側的遲到付款帳本要用 `YSOrderStatusSets::is_paid()`，物流這一側的貨態通知要用 `label_callback_authority()`，兩者都只在 3.0.2 才有。
- YS CART 低於 3.0.2 的站若先更新了本外掛，遲到付款帳本在呼叫 `is_paid()` 前會先檢查類別與方法是否存在，沒有就當作不是重複付款，帳本、訂單事件與 error log 照常寫入。

下列 YS CART 介面有就用、沒有就走退路，都不影響最低版本 3.0.2：

- `YSPaymentLateSuccess`（YS CART 3.0.5 起才有）：有時，信用卡、分期、LINE Pay、Apple Pay 的顧客沒付款就離開，15 分鐘後可以重新付款；藍新已收到款但沒有入帳的付款會留下 YS CART 讀得到的紀錄，不再開放重新付款，店家信由 YS CART 寄（action `ys_ec_payment_late_success_recorded`，同一筆只寄一次）。沒有時，照 1.1.2 的做法，要等訂單關閉，店家信由外掛自己寄。
- filter `ys_ec_offline_code_payment_methods`、`ys_ec_payment_code_unpaid`：YS CART 3.0.7 起才會呼叫。外掛用前一個說明 ATM、超商代碼給的是繳費號碼（超商條碼繳費後 2～3 天才通知，不列），用後一個說明哪一筆只取了號碼、還沒有繳。更早的 YS CART 不呼叫，照舊。
- `YSRefundHandler::logs_gateway_refusal()`：YS CART 會把金流拒絕退款的原因寫進訂單紀錄的版本才有。有而且回 true 時由 YS CART 寫，外掛不寫；沒有時由外掛寫，同一次退款只有一筆。
- 元件能力 `layout.field_rows`（`YSAdminUi::supports()`）：YS CART 3.0.7 起才有。有時，藍新設定頁的欄名在左、欄位在右，「儲存設定」放在跟著捲動的頁首；沒有時照舊放在表單最下面。
- 訂單頁「重選超商」：選完門市時把訂單編號一起交給訂單頁。YS CART 3.0.7 起，訂單頁會核對是不是同一張訂單並回覆；更早的版本由外掛自己先看原本那一頁還是不是同一張訂單，不是就不送。
- filter `ys_ec_shipping_merchant_trade_no`（`YSShippingDispatchAuthority::MERCHANT_TRADE_NO_FILTER`，YS CART 3.0.2.1.6 起）：先付款、到超商只取貨的訂單，物流單送付款時的商店訂單編號（藍新《物流服務技術串接手冊》：金流訂單成立後才建立物流單；編號不同時藍新回 1107）。沒有時，這類訂單在送出前擋下，請先更新 YS CART。貨到付款的訂單，上一次沒有收到藍新的回覆時，再建立會先用上一次的編號向藍新查，已經建好就接回，沒有才用同一個編號送出；沒有這個 filter 時接不回來，藍新已經有時不建立第二張，請先更新 YS CART。請店家到藍新後台核對過的，5 分鐘內再按只會再寫一次同一句，滿 5 分鐘再按才用新的編號建立。
- `YSProviderFirstEnable::open_unwritten()`：YS CART 3.0.6 起才有。有時，「金流設置」那一列連付款方式自己的開關一起看，關著的藍新付款方式都可以在那裡直接打開；沒有時，還在結帳清單裡（或清單沒存過）卻關著的那一列鎖住，請到藍新設定頁打開。
- filter `ys_ec_available_payment_gateways` 的運送方式參數、`ys_ec_available_shipping_methods` 的品項與小計參數、`ys_ec_validate_store_selection` 的應付 0 元參數、`ys_ec_shipping_method_setup_note`、閘道的 `get_setup_url()`：YS CART 3.0.6 起才有。有時，選藍新超商取貨只列藍新付款與有勾選這一種的貨到付款，配不上的運送方式不列，後台附上連結。沒有時，結帳頁的清單照舊。
- `YSPaymentLifecycleService::credit_superseded_payment()`：YS CART 3.0.6 起才有。有時，先前送出的藍新付款付款成功會自動入帳（訂單還在等付款的記成已付款，已關單而沒收過款的恢復成已付款）；沒有時，照 1.1.1 記錄並寄信請店家核對，設定頁顯示一行灰字，說明自動入帳需要 YS CART 3.0.6 以上。
- `YSInboundPermission::check_failed_verification()`：v3.0.2 有（`src/Security/YSInboundPermission.php` :96）。沒有時，付款導回、物流貨態通知與選店回呼維持驗章前計數；付款通知由外掛自己檢查，只計驗章失敗。
- `YSShippingPipelineService::recover_pending_hook()`：v3.0.2 有（`src/Services/Shipping/YSShippingPipelineService.php` :591）。沒有時，物流 hook 發布回 false 就不寫處理標記，回 500 讓藍新重送。
- `YSProviderLifecycleState::set_provider_methods_enabled()`、`YSInboundPermission::record_verification_outcome()`、`YSOrder::find_checked()`：v3.0.2 沒有。有就用；沒有時，第一個改用 `update_methods_state()` 寫入後讀回確認，第二個照上面的驗章計數規則，第三個改用外掛自己的查單判讀。
- `YSProviderLifecycleState::set_provider_enabled()`：v3.0.2 有（`src/Core/Provider/YSProviderLifecycleState.php` :56），回 void，外掛寫入後讀回核對；回 bool 的版本直接用回傳值。

## Installation

1. Install and activate YS CART.
2. Install and activate this plugin.
3. Open YS CART payment settings and configure NewebPay.
4. Enable the payment and logistics methods you want to expose at checkout.

## Callback URLs

Set these in NewebPay if the merchant portal requires explicit URLs:

- NotifyURL: `/wp-json/ys-ecommerce/v1/newebpay/notify`
- ReturnURL: `/wp-json/ys-ecommerce/v1/newebpay/return`
- CustomerURL (ATM, CVS code, barcode): same address as ReturnURL. Whether the content is an issued payment code or a payment is decided only by the verified content.
- Store callback: `/wp-json/ys-ecommerce/v1/newebpay/store-callback`
- Shipping notify: `/wp-json/ys-ecommerce/v1/newebpay/shipping-notify`（要提供給藍新客服登記，配送中、到店的狀態才會自動更新；建單時帶的 NotifyURL 只通知取貨完成。沒有登記時，在訂單頁按「查詢狀態」）

The plugin also sends these URLs in each MPG request. ReturnURL and CustomerURL then
carry the order ID and its key (`order`, `key`), so a customer whose result cannot be
read still lands on their own order. The pair only decides which page to show; it never
records a payment or changes an order. It is left out when the address would pass
NewebPay's 200-character limit.
Store callback and shipping notify routes are provider-facing callback routes
and should not be called by browser UI.

## Headless logistics

For convenience-store logistics, request the YS CART store-map route with the
selected shipping method ID:

```json
{
  "shipping_id": "ys_ec_newebpay_ship_711_c2c"
}
```

Route:

```text
POST /wp-json/ys-ecommerce-headless/v1/stores/newebpay/map-url
```

Submit the returned `action_url` and `fields` as a top-level browser form post
or popup form post.

The site asks NewebPay first. When NewebPay refuses to open the map, the route answers
400 `map_url_failed` with a sentence that can be shown to the customer as it is, and no
`fields`. The reason is written to the system log and shown on the logistics tab of the
NewebPay settings page.

## Release

Build the distributable ZIP:

```bash
php bin/build-release.php
```

The ZIP is written to `artifacts/ys-cart-newebpay-{version}.zip`.

## Security Notes

- HashKey and HashIV are stored through YS CART encrypted settings.
- Secrets are never exposed to frontend JavaScript.
- NotifyURL verifies `TradeSha` before decrypting `TradeInfo`.
- Optional `CheckCode` is verified when NewebPay includes it.
- Raw callback payload is stored only when debug mode is enabled.
- Requests to NewebPay identify themselves as `YS-CART-NewebPay/{version}`; the site address is not sent.
- Log lines about failed requests keep the first 200 characters of the answer, with card and account digits,
  mail addresses, phone numbers, names, and the keys masked first.
