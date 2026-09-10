# Changelog

## [1.0.12] - 2026-09-10

### Fixed

退款路徑的一整輪加固，主題只有一個：**不確定的結果不得被當成失敗**。把「結果不明」
誤標成失敗，core 就會解除凍結、允許再退一次——而藍新那邊可能已經退了。

- **R6-F3｜送出前先落盤**：`process_refund` 原本「先送藍新、後寫 history」，而且寫入
  結果被忽略。crash 或寫入失敗時退款已經執行、本地卻沒有紀錄，重試就是重送。
  改為送出**之前**先寫 `submitting` entry（含 `refund_order_id` 與署名），寫入失敗
  即中止（金流未動、訊息明示「未送出」、可安全重試）；同 signature 的 `submitting`
  entry 一律凍結不重送。送出後以 fresh read 更新結果，避免 stale `payment_detail`
  洗掉 core 的 finalization ledger。藍新已受理但結果寫入失敗時仍回 success 加警示，
  不讓 core 誤判成 aborted。
- **R7-F1｜typed outcome**：client timeout 原本一律回 false，gateway 因此落盤
  `status='failed'`，同一個 UUID 重試會產生新的 `refund_order_id` 再送一次。現在
  連線層失敗與 HTTP 非 2xx 標為 indeterminate（落盤 `submitting`、凍結），HTTP 2xx
  但 `Status` ≠ SUCCESS 才是 provider 明確拒絕（落盤 `failed`、可重試），並把
  typed outcome 交給 core 決定凍不凍結。
- **R8-F1｜2xx 不等於成功**：HTTP 2xx 只代表傳輸完成。舊版把「2xx 但回應無法解析
  成陣列或缺 `Status`」歸成 terminal failure；現在那一類回 indeterminate（維持凍結、
  要求人工核定），只有 `Status` 存在且 ≠ SUCCESS 才算明確拒絕。
- **R14｜webhook 寫入改 CAS**：`payment_detail` 原本是整包盲寫（進場即 stale 的
  read-modify-write），會在 core 退款 CAS 成功之後反向把整個 ledger 覆蓋回去。改成
  fresh read → mutator → 真 CAS（`WHERE payment_detail = 舊 raw`）→ bounded retry；
  同值即冪等 no-op，SQL 失敗不重試。`gateway_trade_no` 與 CVS 門市欄位同語句 SET。
  寫入失敗時消費回傳中止、不進行狀態轉換（`persist_failed`）。
- 移除 vendored Hub client 的 WooCommerce HPOS 相容宣告。YS CART 不是 WooCommerce，
  這段 `before_woocommerce_init` 在這裡沒有意義（`ys-cart-content-access` v1.0.6
  已先修掉同一段，本版讓兩邊一致）。

### Added

- 依 core v2.56.4 協定宣告閘道退款能力，並改用 method-level capability whitelist
  對應 `process_refund`。

## [1.0.11] - 2026-06-12

### Security
- Webhook and reconcile now pass the gateway-reported `Amt` (already protected
  by the TradeSha/CheckCode signature) into the payment detail DTO so YS CART
  core verifies `paid_amount` against the order total before marking the order
  paid. Previously the amount guard was a no-op for NewebPay because no
  `paid_amount` was supplied.
