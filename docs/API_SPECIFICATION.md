# API specification

Base URL: `/api/v1`. JSON only. All endpoints except `auth/login` and `auth/status` need an
authenticated session.

## Auth flow (Sanctum SPA)

```text
GET  /sanctum/csrf-cookie          → sets XSRF-TOKEN cookie
POST /api/v1/auth/login            {username, password, remember?}
GET  /api/v1/auth/me
POST /api/v1/auth/logout
PUT  /api/v1/auth/password         {current_password, password, password_confirmation}
```

Send `X-XSRF-TOKEN` (value of the cookie) and `Accept: application/json` on every request.
Axios does the XSRF part automatically with `withCredentials` + `withXSRFToken`.

## Envelope

Every response:

```json
{
  "status": 200,
  "message": "OK",
  "data": { },
  "errors": [],
  "execution": "8ms",
  "version": "1.0.0"
}
```

Errors (≥ 400) carry the details in `errors` and `data` is `[]`. Validation errors are `400`
with `errors` = `{field: [messages]}` and `message` = the first message.

Paginated lists put the Laravel paginator in `data` (`data.data`, `data.current_page`,
`data.last_page`, `data.total`, `data.per_page`). `per_page` defaults to 12.

## Long-running operations

Endpoints that start background work return `202` with:

```json
{ "data": { "operation_id": "9b1d...", "status": "queued" } }
```

Poll `GET /api/v1/operations/{id}` →
`{id, type, status: queued|running|succeeded|failed, progress 0-100, log: [...], result, error, started_at, finished_at}`.

## Endpoints

The full, current endpoint list (with request fields) is maintained in the table below.
Request validation rules live in `backend/app/Http/Requests/API/REST/V1/Dashboard/*`.

_(filled in as endpoints land — see bottom of file)_
