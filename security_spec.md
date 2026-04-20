# Firestore Security Specification: S Dental Center

## Data Invariants
1. **User Identity Isolation**: A user can only read/write their own profile in `/users/{userId}`.
2. **Role-Based Access**:
    - **Admin/Owner**: Full access to all collections.
    - **Doctor**: Can read all patient data, read/write clinical notes (appointments/patients), but limited financial access.
    - **Receptionist**: Can manage appointments and patient basic info, but not clinical notes or full financial overrides.
    - **Accountant**: Full access to invoices and payments.
3. **Relational Integrity**:
    - A `Payment` or `Invoice` must be linked to a valid `Patient`.
    - An `Appointment` must be linked to a valid `Patient`.
4. **Immutability**: `createdAt` and `ownerId`/`createdBy` fields must never change.
5. **Temporal Integrity**: `updatedAt` and `createdAt` must match `request.time`.
6. **Hardened IDs**: Document IDs must be within 1-128 characters and match `^[a-zA-Z0-9_\\-]+$`.

## The "Dirty Dozen" Payloads (Red Team Test Cases)

| ID | Description | Target Collection | Payload Snippet | Expected Result |
|----|-------------|-------------------|-----------------|-----------------|
| D1 | Identity Spoofing | `/users/{targetId}` | `{ "role": "admin", "uid": "victim" }` | `PERMISSION_DENIED` |
| D2 | Privilege Escalation | `/users/{myId}` | `{ "role": "admin" }` (Update) | `PERMISSION_DENIED` |
| D3 | Orphaned Record | `/payments/{id}` | `{ "patientId": "non-existent-id" }` | `PERMISSION_DENIED` |
| D4 | Timestamp Fraud | `/patients/{id}` | `{ "createdAt": "2020-01-01T00:00:00Z" }` | `PERMISSION_DENIED` |
| D5 | ID Poisoning | `/patients/{giant-id}` | (1KB string ID) | `PERMISSION_DENIED` |
| D6 | Shadow Field | `/invoices/{id}` | `{ "total": 100, "isVerifiedBySystem": true }` | `PERMISSION_DENIED` |
| D7 | Resource Exhaustion | `/patients/{id}` | `{ "details": "A" * 1024 * 1024 }` | `PERMISSION_DENIED` |
| D8 | Cross-Branch Access | `/appointments/{id}` | (User from Branch A reading Branch B) | `PERMISSION_DENIED` |
| D9 | Terminal State Hack | `/appointments/{id}` | (Updating a 'completed' appointment) | `PERMISSION_DENIED` |
| D10| PII Blanket Read | `/patients` | `getDocs(collection(db, "patients"))` (as non-staff) | `PERMISSION_DENIED` |
| D11| Ghost Payment | `/payments/{id}` | `{ "amount": -100 }` | `PERMISSION_DENIED` |
| D12| Unauthorized Delete | `/invoices/{id}` | (Receptionist deleting a paid invoice) | `PERMISSION_DENIED` |

## Test Runner Plan
- Location: `/src/tests/firestore.rules.test.ts`
- Environment: `@firebase/rules-unit-testing`
- Coverage: All 12 payloads and standard authorized flows.
