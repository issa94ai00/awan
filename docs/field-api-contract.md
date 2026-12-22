# Awaan POS — Field API contract

Generated from the live routes and controller validation rules by `php artisan field:contract` (see `app/Console/Commands/FieldContract.php`). Do not edit by hand.

## Conventions

- Base URL: `/api/v1/field`. All routes require `Authorization: Bearer <Sanctum token>` (from `POST /api/v1/auth/login`).
- `X-App-Version: <semver>` on every request. Builds below the server's `field_min_app_version` get HTTP **426** with `code: app_update_required` and `min_version`.
- `X-Device-Time: <ISO-8601>` on every request. The server stores it beside its own time and answers with `X-Server-Time` and `X-Clock-Skew-Seconds`.
- `Idempotency-Key: <string ≤100>` on every write queued offline. The first response is stored for the same token + method + path + key and replayed on retries; 5xx and 401/408/409/419/429 are never stored. A request still in flight returns **409** — retry later.
- Envelope: `{ success: bool, message?: string, data: ... }`. Validation failures are **422** with `errors`. Missing permission is **403**.
- Order refusals (422) carry `data.reason`: `insufficient_stock`, `supply_confirmation_required` (answer by resending with `supply_from_main: true`, same `Idempotency-Key`), `variant_required`, `variant_mismatch`. Only 2xx responses are stored under a key, so a corrected retry with the same key runs again.
- `GET /field/me` returns `data.settings.require_variant`. When true (admin setting `field_require_variant`), every order and preview line for a product that has variants must send `product_variant_id`.
- Rate limits: `POST /auth/login` is limited per account and address (a 429 carries `code: rate_limited`, `retry_after` seconds and a `Retry-After` header); every `/field/*` route is limited per signed-in user (240 per minute, sized for an offline-queue replay). On 429 wait `retry_after` and resend the same operation with the same `Idempotency-Key` — a 429 is never stored.
- A 401 with `code: session_revoked` means an admin ended this phone's session (lost or stolen device): wipe local data and sign out. Any other 401 is an ordinary expired or invalid token.
- `GET /field/me` also returns `data.settings.arrival_radius_m` (setting `field_arrival_radius_m`, 0 = off). When above 0, a check-in farther than that from the customer's saved location is refused with 422 `data.reason: too_far` — unless `data.settings.arrival_strict` is false (setting `field_arrival_strict`), in which case it is accepted and flagged `is_remote_checkin: true`. Every check-in with a known customer location stores `distance_m`.
- Permission names below are Spatie permissions; admins bypass them.

## Endpoints

### `POST /field/approvals/customers/{customer}/approve`

Permission: `field.approvals.manage`

Handler: `FieldApprovalController::approve`

### `POST /field/approvals/customers/{customer}/reject`

Permission: `field.approvals.manage`

Handler: `FieldApprovalController::reject`

| Field | Rules |
|---|---|
| `note` | `required\|string\|max:500` |

### `GET /field/approvals/customers`

Permission: `field.approvals.manage`

Handler: `FieldApprovalController::pending`

### `GET /field/collections/customers/{customer}/account`

Permission: `field.collect`

Handler: `FieldCollectionController::account`

### `GET /field/collections/outstanding`

Permission: `field.collect`

Handler: `FieldCollectionController::outstanding`

| Field | Rules |
|---|---|
| `customer_id` | `nullable\|integer\|exists:customers,id` |

### `POST /field/collections`

Permission: `field.collect`

Handler: `FieldCollectionController::collect`

| Field | Rules |
|---|---|
| `invoice_id` | `required\|integer\|exists:invoices,id` |
| `amount` | `required\|numeric\|min:0.01` |
| `payment_method` | `nullable\|in:cash,card,bank_transfer,check` |
| `reference` | `nullable\|string\|max:100` |
| `notes` | `nullable\|string\|max:1000` |

### `PUT /field/customers/{customer}/location`

Handler: `FieldCustomerController::location`

| Field | Rules |
|---|---|
| `latitude` | `required\|numeric\|between:-90,90` |
| `longitude` | `required\|numeric\|between:-180,180` |

### `POST /field/customers`

Handler: `FieldCustomerController::store`

| Field | Rules |
|---|---|
| `name` | `required\|string\|max:255` |
| `phone` | `required , string , max:30 , new PhoneNumber` |
| `company` | `nullable\|string\|max:255` |
| `address` | `nullable\|string\|max:1000` |
| `city` | `nullable\|string\|max:255` |
| `latitude` | `nullable\|numeric\|between:-90,90` |
| `longitude` | `nullable\|numeric\|between:-180,180\|required_with:latitude` |

### `GET /field/inventory/movements`

Handler: `FieldInventoryController::movements`

### `GET /field/inventory/products/{product}`

Handler: `FieldInventoryController::product`

### `GET /field/inventory`

Handler: `FieldInventoryController::index`

### `POST /field/invoices/{invoice}/printed`

Permission: `sales.view|field.collect`

Handler: `FieldCollectionController::printed`

### `POST /field/location/consent`

Handler: `FieldLocationController::consent`

| Field | Rules |
|---|---|
| `granted` | `required\|boolean` |

### `GET /field/location/{employee}`

Permission: `field.team.view`

Handler: `FieldLocationController::trail`

### `POST /field/location`

Handler: `FieldLocationController::store`

| Field | Rules |
|---|---|
| `points` | `required\|array\|min:1\|max:500` |
| `points.*.latitude` | `required\|numeric\|between:-90,90` |
| `points.*.longitude` | `required\|numeric\|between:-180,180` |
| `points.*.accuracy` | `nullable\|numeric\|min:0` |
| `points.*.recorded_at` | `nullable\|date` |

### `GET /field/me`

Handler: `FieldSessionController::me`

### `POST /field/orders/preview`

Handler: `FieldOrderController::preview`

| Field | Rules |
|---|---|
| `warehouse_id` | `nullable\|integer\|exists:warehouses,id` |
| `items` | `required\|array\|min:1` |
| `items.*.product_id` | `required\|integer\|exists:products,id` |
| `items.*.product_variant_id` | `nullable\|integer\|exists:product_variants,id` |
| `items.*.quantity` | `required\|integer\|min:1` |

### `PUT /field/orders/{salesOrder}/assign`

Handler: `FieldOrderController::assign`

| Field | Rules |
|---|---|
| `employee_id` | `nullable\|integer\|exists:employees,id` |

### `POST /field/orders/{salesOrder}/convert-to-invoice`

Handler: `FieldOrderController::convertToInvoice`

### `POST /field/orders/{salesOrder}/proof-of-delivery`

Permission: `field.deliver`

Handler: `FieldCollectionController::proof`

| Field | Rules |
|---|---|
| `recipient_name` | `required\|string\|max:255` |
| `signature` | `nullable\|image\|max:4096` |
| `photo` | `nullable\|image\|max:8192` |
| `latitude` | `nullable\|numeric\|between:-90,90` |
| `longitude` | `nullable\|numeric\|between:-180,180\|required_with:latitude` |
| `notes` | `nullable\|string\|max:1000` |

### `POST /field/orders/{salesOrder}/transition`

Handler: `FieldOrderController::transition`

| Field | Rules |
|---|---|
| `status` | `required\|in:confirmed,processing,shipped,delivered,cancelled` |
| `note` | `nullable\|string\|max:500` |
| `tracking_number` | `nullable\|string\|max:120` |
| `carrier` | `nullable\|string\|max:120` |
| `assigned_employee_id` | `nullable\|exists:employees,id` |
| `settle` | `nullable\|boolean` |
| `settlement_amount` | `nullable\|numeric\|min:0.01` |
| `payment_method` | `nullable\|in:cash,card,bank_transfer,check` |
| `payment_reference` | `nullable\|string\|max:100` |

### `GET /field/orders/{salesOrder}`

Handler: `FieldOrderController::show`

### `GET /field/orders`

Handler: `FieldOrderController::index`

### `POST /field/orders`

Handler: `FieldOrderController::store`

| Field | Rules |
|---|---|
| `warehouse_id` | `nullable\|integer\|exists:warehouses,id` |
| `customer_id` | `nullable\|integer\|exists:customers,id` |
| `customer_name` | `required_without:customer_id\|nullable\|string\|max:255` |
| `customer_phone` | `required_without:customer_id , nullable , string , max:30 , new PhoneNumber` |
| `fulfillment_type` | `nullable\|in:ship,pickup,delivery` |
| `expected_delivery` | `nullable\|date` |
| `shipping_address` | `nullable\|string\|max:500` |
| `notes` | `nullable\|string\|max:1000` |
| `discount` | `nullable\|numeric\|min:0` |
| `tax` | `nullable\|numeric\|min:0` |
| `shipping_cost` | `nullable\|numeric\|min:0` |
| `confirm` | `nullable\|boolean` |
| `supply_from_main` | `nullable\|boolean` |
| `items` | `required\|array\|min:1` |
| `items.*.product_id` | `required\|integer\|exists:products,id` |
| `items.*.product_variant_id` | `nullable\|integer\|exists:product_variants,id` |
| `items.*.quantity` | `required\|integer\|min:1` |
| `items.*.discount` | `nullable\|numeric\|min:0` |

### `GET /field/replenishment/suggestions`

Handler: `FieldReplenishmentController::suggestions`

### `POST /field/replenishment/{id}/approve`

Handler: `FieldReplenishmentController::approve`

| Field | Rules |
|---|---|
| `fulfillment_method` | `required\|in:delivery,pickup` |

### `POST /field/replenishment/{id}/cancel`

Handler: `FieldReplenishmentController::cancel`

| Field | Rules |
|---|---|
| `reason` | `nullable\|string\|max:500` |

### `POST /field/replenishment/{id}/receive`

Handler: `FieldReplenishmentController::receive`

| Field | Rules |
|---|---|
| `items` | `nullable\|array` |
| `items.*.product_id` | `required_with:items\|integer` |
| `items.*.quantity_received` | `required_with:items\|integer\|min:0` |

### `GET /field/replenishment/{id}`

Handler: `FieldReplenishmentController::show`

### `GET /field/replenishment`

Handler: `FieldReplenishmentController::index`

### `POST /field/replenishment`

Handler: `FieldReplenishmentController::store`

| Field | Rules |
|---|---|
| `to_warehouse_id` | `nullable\|integer\|exists:warehouses,id` |
| `from_warehouse_id` | `nullable\|integer\|exists:warehouses,id` |
| `notes` | `nullable\|string\|max:1000` |
| `preferred_fulfillment_method` | `nullable\|in:delivery,pickup` |
| `items` | `required\|array\|min:1` |
| `items.*.product_id` | `required\|integer\|exists:products,id` |
| `items.*.quantity` | `required\|integer\|min:1` |

### `POST /field/returns/{returnRequest}/approve`

Permission: `field.returns.review`

Handler: `FieldReturnController::approve`

### `POST /field/returns/{returnRequest}/reject`

Permission: `field.returns.review`

Handler: `FieldReturnController::reject`

| Field | Rules |
|---|---|
| `note` | `required\|string\|max:500` |

### `GET /field/returns`

Handler: `FieldReturnController::index`

### `POST /field/returns`

Handler: `FieldReturnController::store`

| Field | Rules |
|---|---|
| `customer_id` | `required\|integer\|exists:customers,id` |
| `invoice_id` | `nullable\|integer\|exists:invoices,id` |
| `reason` | `nullable\|string\|max:500` |
| `items` | `required\|array\|min:1` |
| `items.*.product_id` | `required\|integer\|exists:products,id` |
| `items.*.quantity` | `required\|numeric\|min:0.001` |
| `items.*.note` | `nullable\|string\|max:255` |

### `GET /field/routes`

Handler: `FieldVisitController::routes`

### `POST /field/routes`

Permission: `field.team.view`

Handler: `FieldVisitController::storeRoute`

| Field | Rules |
|---|---|
| `name` | `required\|string\|max:255` |
| `employee_id` | `required\|integer\|exists:employees,id` |
| `weekday` | `nullable\|integer\|between:0,6` |

### `POST /field/team/{employee}/revoke-sessions`

Permission: `field.team.view`

Handler: `FieldTeamController::revokeSessions`

### `GET /field/team`

Permission: `field.team.view`

Handler: `FieldTeamController::index`

### `POST /field/visits/{visit}/check-in`

Handler: `FieldVisitController::checkIn`

| Field | Rules |
|---|---|
| `latitude` | `required\|numeric\|between:-90,90` |
| `longitude` | `required\|numeric\|between:-180,180` |
| `accuracy` | `nullable\|numeric\|min:0` |
| `battery_level` | `nullable\|integer\|between:0,100` |

### `POST /field/visits/{visit}/check-out`

Handler: `FieldVisitController::checkOut`

| Field | Rules |
|---|---|
| `outcome` | `required\|in:` |
| `outcome_notes` | `nullable\|string\|max:2000` |
| `latitude` | `nullable\|numeric\|between:-90,90` |
| `longitude` | `nullable\|numeric\|between:-180,180\|required_with:latitude` |

### `POST /field/visits/{visit}/photos`

Handler: `FieldVisitController::addPhoto`

| Field | Rules |
|---|---|
| `photo` | `required\|image\|max:8192` |
| `caption` | `nullable\|string\|max:255` |

### `POST /field/visits/{visit}/skip`

Handler: `FieldVisitController::skip`

| Field | Rules |
|---|---|
| `outcome_notes` | `required\|string\|max:2000` |

### `GET /field/visits`

Handler: `FieldVisitController::index`

### `POST /field/visits`

Handler: `FieldVisitController::store`

| Field | Rules |
|---|---|
| `employee_id` | `$scoped ? nullable : required , integer , exists:employees,id` |
| `customer_id` | `required\|integer\|exists:customers,id` |
| `route_id` | `nullable\|integer\|exists:field_routes,id` |
| `planned_date` | `required\|date` |
| `sequence` | `nullable\|integer\|min:0` |

