# SMSHarbor Protocol Specification

- **OpenAPI 3.1:** [openapi.yaml](../protocol/openapi.yaml)
- **State Machine:** [state_machine.json](../protocol/state_machine.json)
- **Golden Vectors:** [golden_vectors.json](../protocol/fixtures/golden_vectors.json)

## States & Guarantees
`QUEUED`, `SCHEDULED`, `LEASED`, `ACCEPTED_BY_DEVICE`, `SENDING`, `SENT`, `DELIVERED`, `PARTIALLY_SENT`, `FAILED`, `RETRY_PENDING`, `UNKNOWN`, `EXPIRED`, `CANCELLED`.
- `POST /api/v1/messages` returns `202 Accepted` (`QUEUED`), never `DELIVERED`.
- `LEASED` expires to `QUEUED` only if `acked_at IS NULL`; if `acked_at IS NOT NULL`, it expires to `UNKNOWN`.
- `POST /api/v1/messages/{id}/retry` is permitted **only** from `FAILED`.
