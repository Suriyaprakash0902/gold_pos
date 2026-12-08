# REST API reference

Base: `/api/v1` (tenant) and `/api/platform/v1` (super admin, MFA required). Auth: Sanctum SPA cookies – call `GET /sanctum/csrf-cookie`, then send `X-XSRF-TOKEN`.

## Conventions
* `X-Location-Id` selects the active location (verified against assignments on every request).
* `Idempotency-Key` is **required** on bill / payment / transfer / adjustment / exchange creation; replays return the original response (`Idempotent-Replay: true`).
* Lists: `?page=&per_page=(<=100)&sort=field|-field&q=` → `{data, meta:{current_page,last_page,per_page,total}}`.
* Errors: `{message, code, errors?, request_id}`; codes include `validation_error`, `approval_required`, `forbidden`, `location_forbidden`, `conflict`, `support_read_only`, `subscription_expired`, `mfa_required`.
* Every response carries `X-Request-Id`. Rate limits: 240/min per user, login 5/min per email+IP, exports 10/min.

## Endpoints

| Method | Path | Controller action |
|---|---|---|
| GET | `/api/health` | Closure |
| GET | `/api/platform/v1/audit-logs` | PlatformController@auditLogs |
| GET | `/api/platform/v1/dashboard` | PlatformController@dashboard |
| GET | `/api/platform/v1/failed-jobs` | PlatformController@failedJobs |
| GET | `/api/platform/v1/login-activity` | PlatformController@loginActivity |
| POST | `/api/platform/v1/mfa/enable` | AuthController@mfaEnable |
| POST | `/api/platform/v1/mfa/setup` | AuthController@mfaSetup |
| POST | `/api/platform/v1/mfa/verify` | AuthController@mfaVerify |
| GET | `/api/platform/v1/plans` | PlatformController@plans |
| POST | `/api/platform/v1/plans` | PlatformController@savePlan |
| PUT | `/api/platform/v1/plans/{id}` | PlatformController@savePlan |
| POST | `/api/platform/v1/support/{session}/end` | PlatformController@endSupport |
| GET | `/api/platform/v1/tenants` | PlatformController@tenants |
| POST | `/api/platform/v1/tenants` | PlatformController@storeTenant |
| GET | `/api/platform/v1/tenants/{tenant}` | PlatformController@showTenant |
| PUT | `/api/platform/v1/tenants/{tenant}` | PlatformController@updateTenant |
| POST | `/api/platform/v1/tenants/{tenant}/locations` | PlatformController@addLocation |
| POST | `/api/platform/v1/tenants/{tenant}/status` | PlatformController@setTenantStatus |
| POST | `/api/platform/v1/tenants/{tenant}/subscriptions` | PlatformController@renewSubscription |
| POST | `/api/platform/v1/tenants/{tenant}/support` | PlatformController@startSupport |
| GET | `/api/v1/approvals` | ApprovalController@index |
| POST | `/api/v1/approvals` | ApprovalController@store |
| GET | `/api/v1/approvals/counts` | ApprovalController@counts |
| GET | `/api/v1/approvals/{approval}` | ApprovalController@show |
| POST | `/api/v1/approvals/{approval}/cancel` | ApprovalController@cancel |
| POST | `/api/v1/approvals/{approval}/decide` | ApprovalController@decide |
| GET | `/api/v1/audit-logs` | AdminController@auditLogs |
| POST | `/api/v1/auth/login` | AuthController@login |
| POST | `/api/v1/auth/logout` | AuthController@logout |
| POST | `/api/v1/auth/mfa/enable` | AuthController@mfaEnable |
| POST | `/api/v1/auth/mfa/setup` | AuthController@mfaSetup |
| POST | `/api/v1/auth/mfa/verify` | AuthController@mfaVerify |
| POST | `/api/v1/auth/password` | AuthController@changePassword |
| GET | `/api/v1/cash-registers` | FinanceController@registers |
| POST | `/api/v1/cash-registers` | FinanceController@storeRegister |
| POST | `/api/v1/cash-registers/close` | FinanceController@closeRegister |
| POST | `/api/v1/cash-registers/movement` | FinanceController@cashMovement |
| POST | `/api/v1/cash-registers/open` | FinanceController@openRegister |
| GET | `/api/v1/cash-registers/sessions` | FinanceController@sessions |
| GET | `/api/v1/cash-registers/sessions/{session}` | FinanceController@sessionDetail |
| POST | `/api/v1/categories` | MasterDataController@storeCategory |
| PUT | `/api/v1/categories/{category}` | MasterDataController@updateCategory |
| DELETE | `/api/v1/categories/{category}` | MasterDataController@destroyCategory |
| GET | `/api/v1/customers` | PartyController@customers |
| POST | `/api/v1/customers` | PartyController@storeCustomer |
| GET | `/api/v1/customers/duplicates` | PartyController@duplicates |
| GET | `/api/v1/customers/walk-in` | PartyController@walkIn |
| GET | `/api/v1/customers/{customer}` | PartyController@showCustomer |
| PUT | `/api/v1/customers/{customer}` | PartyController@updateCustomer |
| POST | `/api/v1/customers/{customer}/advance` | PartyController@receiveAdvance |
| GET | `/api/v1/customers/{customer}/ledger` | PartyController@customerLedger |
| GET | `/api/v1/dashboard` | DashboardController@index |
| GET | `/api/v1/exchanges` | ExchangeController@index |
| POST | `/api/v1/exchanges` | ExchangeController@store |
| POST | `/api/v1/exchanges/preview` | ExchangeController@preview |
| GET | `/api/v1/exchanges/{exchange}` | ExchangeController@show |
| POST | `/api/v1/exchanges/{exchange}/settle` | ExchangeController@settle |
| GET | `/api/v1/expense-categories` | FinanceController@expenseCategories |
| POST | `/api/v1/expense-categories` | FinanceController@storeExpenseCategory |
| GET | `/api/v1/expenses` | FinanceController@expenses |
| POST | `/api/v1/expenses` | FinanceController@storeExpense |
| POST | `/api/v1/expenses/{expense}/reverse` | FinanceController@reverseExpense |
| GET | `/api/v1/inventory` | InventoryController@summary |
| GET | `/api/v1/inventory/aging` | InventoryController@aging |
| GET | `/api/v1/inventory/movements` | InventoryController@movements |
| GET | `/api/v1/locations` | AdminController@locations |
| POST | `/api/v1/locations` | AdminController@saveLocation |
| POST | `/api/v1/locations/switch` | AuthController@switchLocation |
| PUT | `/api/v1/locations/{id}` | AdminController@saveLocation |
| GET | `/api/v1/masters` | MasterDataController@masters |
| GET | `/api/v1/me` | AuthController@me |
| GET | `/api/v1/metal-rates` | MetalRateController@index |
| POST | `/api/v1/metal-rates` | MetalRateController@store |
| GET | `/api/v1/metal-rates/current` | MetalRateController@current |
| GET | `/api/v1/metal-rates/resolve` | MetalRateController@resolve |
| POST | `/api/v1/metals` | MasterDataController@storeMetal |
| GET | `/api/v1/notifications` | AdminController@notifications |
| POST | `/api/v1/notifications/read` | AdminController@readNotifications |
| GET | `/api/v1/old-metal` | ExchangeController@batches |
| POST | `/api/v1/old-metal/{batch}/status` | ExchangeController@transitionBatch |
| GET | `/api/v1/payments` | FinanceController@payments |
| GET | `/api/v1/permissions` | AdminController@permissionCatalogue |
| GET | `/api/v1/products` | ProductController@index |
| POST | `/api/v1/products` | ProductController@store |
| GET | `/api/v1/products/export` | ProductController@export |
| POST | `/api/v1/products/import` | ProductController@import |
| GET | `/api/v1/products/lookup` | ProductController@lookup |
| GET | `/api/v1/products/{product}` | ProductController@show |
| PUT | `/api/v1/products/{product}` | ProductController@update |
| DELETE | `/api/v1/products/{product}` | ProductController@destroy |
| POST | `/api/v1/products/{product}/duplicate` | ProductController@duplicate |
| GET | `/api/v1/purchases` | PurchaseController@index |
| POST | `/api/v1/purchases` | PurchaseController@store |
| POST | `/api/v1/purchases/preview` | PurchaseController@preview |
| GET | `/api/v1/purchases/returns` | PurchaseController@returnsIndex |
| GET | `/api/v1/purchases/{purchase}` | PurchaseController@show |
| PUT | `/api/v1/purchases/{purchase}` | PurchaseController@update |
| POST | `/api/v1/purchases/{purchase}/cancel` | PurchaseController@cancel |
| POST | `/api/v1/purchases/{purchase}/pay` | PurchaseController@pay |
| POST | `/api/v1/purchases/{purchase}/returns` | PurchaseController@storeReturn |
| POST | `/api/v1/purities` | MasterDataController@storePurity |
| PUT | `/api/v1/purities/{purity}` | MasterDataController@updatePurity |
| GET | `/api/v1/reports` | ReportController@index |
| GET | `/api/v1/reports/exports` | ReportController@exports |
| GET | `/api/v1/reports/exports/{export}/download` | ReportController@download |
| GET | `/api/v1/reports/{key}` | ReportController@run |
| GET | `/api/v1/reports/{key}/export` | ReportController@export |
| GET | `/api/v1/roles` | AdminController@roles |
| POST | `/api/v1/roles` | AdminController@saveRole |
| PUT | `/api/v1/roles/{id}` | AdminController@saveRole |
| DELETE | `/api/v1/roles/{id}` | AdminController@deleteRole |
| POST | `/api/v1/roles/{id}/duplicate` | AdminController@duplicateRole |
| GET | `/api/v1/roles/{id}/history` | AdminController@roleHistory |
| GET | `/api/v1/sales` | SaleController@index |
| POST | `/api/v1/sales` | SaleController@store |
| POST | `/api/v1/sales/hold` | SaleController@hold |
| POST | `/api/v1/sales/preview` | SaleController@preview |
| POST | `/api/v1/sales/quick` | SaleController@store |
| POST | `/api/v1/sales/quotation` | SaleController@quotation |
| GET | `/api/v1/sales/returns` | SaleController@returnsIndex |
| GET | `/api/v1/sales/returns/inspection` | SaleController@pendingInspection |
| POST | `/api/v1/sales/returns/items/{item}/inspect` | SaleController@inspect |
| GET | `/api/v1/sales/{sale}` | SaleController@show |
| POST | `/api/v1/sales/{sale}/cancel` | SaleController@cancel |
| POST | `/api/v1/sales/{sale}/collect` | SaleController@collect |
| POST | `/api/v1/sales/{sale}/discard` | SaleController@discardDraft |
| GET | `/api/v1/sales/{sale}/pdf` | SaleController@pdf |
| POST | `/api/v1/sales/{sale}/printed` | SaleController@printed |
| GET | `/api/v1/sales/{sale}/resume` | SaleController@resume |
| POST | `/api/v1/sales/{sale}/returns` | SaleController@storeReturn |
| POST | `/api/v1/sales/{sale}/returns/preview` | SaleController@previewReturn |
| GET | `/api/v1/settings` | AdminController@settings |
| PUT | `/api/v1/settings` | AdminController@updateSettings |
| POST | `/api/v1/settings/logo` | AdminController@uploadLogo |
| GET | `/api/v1/stock-adjustments` | InventoryController@adjustments |
| POST | `/api/v1/stock-adjustments` | InventoryController@storeAdjustment |
| GET | `/api/v1/stock-adjustments/{adjustment}` | InventoryController@showAdjustment |
| GET | `/api/v1/stock-counts` | InventoryController@counts |
| POST | `/api/v1/stock-counts` | InventoryController@openCount |
| GET | `/api/v1/stock-counts/{count}` | InventoryController@showCount |
| POST | `/api/v1/stock-counts/{count}/record` | InventoryController@recordCount |
| POST | `/api/v1/stock-counts/{count}/submit` | InventoryController@submitCount |
| GET | `/api/v1/stock-transfers` | InventoryController@transfers |
| POST | `/api/v1/stock-transfers` | InventoryController@storeTransfer |
| GET | `/api/v1/stock-transfers/{id}` | InventoryController@showTransfer |
| POST | `/api/v1/stock-transfers/{id}/{action}` | InventoryController@transferAction |
| GET | `/api/v1/suppliers` | PartyController@suppliers |
| POST | `/api/v1/suppliers` | PartyController@storeSupplier |
| GET | `/api/v1/suppliers/{supplier}` | PartyController@showSupplier |
| PUT | `/api/v1/suppliers/{supplier}` | PartyController@updateSupplier |
| GET | `/api/v1/suppliers/{supplier}/ledger` | PartyController@supplierLedger |
| POST | `/api/v1/suppliers/{supplier}/pay` | PartyController@paySupplier |
| GET | `/api/v1/tags` | ProductController@tags |
| PUT | `/api/v1/tags/{tag}` | ProductController@updateTag |
| POST | `/api/v1/tax-rates` | MasterDataController@storeTaxRate |
| PUT | `/api/v1/tax-rates/{taxRate}` | MasterDataController@updateTaxRate |
| GET | `/api/v1/users` | AdminController@users |
| POST | `/api/v1/users` | AdminController@storeUser |
| PUT | `/api/v1/users/{id}` | AdminController@updateUser |
| POST | `/api/v1/users/{id}/password` | AdminController@resetUserPassword |

Request bodies are validated by Laravel rules in each controller (`app/Http/Controllers/Api`) and `app/Http/Requests/CheckoutRequest.php` (sale cart).
A machine-readable OpenAPI 3 file is not generated yet – see KNOWN_LIMITATIONS.md.