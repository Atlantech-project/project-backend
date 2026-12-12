# BE-ERR1 · 409 CONFLICT carries its feature key as `message_key`

| | |
| --- | --- |
| Status | In review |
| Phase / package | Cross-cutting · CT-01 errors |
| Sprint · feature | Sprint 4 · all features with business-rule refusals |
| Effort (plan) | 0.5 day |
| Branch | `feature/BE-ERR1-conflict-message-keys` (on top of BE-LK1: both change the OpenAPI version) |
| Depends on | BE-LK1 (OpenAPI 1.29.0) |
| Blocked by | nothing |
| Unblocks | Frontend P-31 and every screen that shows a 409 reason in Arabic |

## 1. What is asked

Frontend Sprint 5 note, item 3: BAPLIE upload and withdraw refusals return 409 with `message_key: errors.conflict` and an
English sentence in `detail`. To show the reason in Arabic the screen has to match the English text. The same holds for
every 409 `CONFLICT` in the API: `ApiProblemException::conflict($key)` used the feature key only to translate `detail`.

**Done when:**

- [ ] Every 409 `CONFLICT` sends the feature key as `message_key` (for example `errors.baplie_files.duplicate_file`);
      `detail` stays its English text, placeholders filled.
- [ ] The two places that built a 409 by hand (`BaplieUploadService`, `BerthingRequestService`) use `conflict()`.
- [ ] OpenAPI 1.30.0: the `Conflict` response says so; CT-01 (v1.6), `error-codes.md` and the FT-06 and FT-07 packs
      updated.

**Out of scope:** renaming keys to the names in the Frontend example (`errors.baplie.parse_in_progress`): the catalogue
keys stay (`errors.baplie_files.parse_pending`). `errors.baplie_files.request_closed` is already a 422 with its key.

## 3. Design

- `ApiProblemException` gets an optional `messageKey`; `conflict(string $messageKey, array $replace = [])` sets it.
- `ProblemRenderer::problem()` sends `$messageKey ?? $code->messageKey()`.
- The audit row of a refused attempt is unchanged (`reason` is still the short outcome).
- The one generic use (`TideConstituentSetService`, a write that lost a race) keeps `errors.conflict`.

## 7. Conflicts and risks

| Finding | Sources that disagree | Proposed resolution | Decided by |
| --- | --- | --- | --- |
| `error-codes.md` says the 409 `detail` "holds a feature key"; the code sent English text | Catalogue vs code | The key is now in `message_key`; the catalogue row is corrected | |
| A client that matched `message_key == errors.conflict` | CT-01 change | Clients branch on `code` (`CONFLICT`), which is unchanged; none matched the key (Frontend note) | |

## 8. Open questions

| # | Question | Answer | Answered by / date |
| --- | --- | --- | --- |
| Q1 | Feature key in `message_key` (not a new member such as `reason_key`)? Recommended: yes, the same place a client already reads, as the Frontend asks | As proposed | Marwan, 2026-12-12 |

## 9. Progress log

- 2026-12-12: built. Renderer test for the exact 409 body; `message_key` assertions added next to the 409 checks in
  the BAPLIE upload and withdraw, request create and user deactivate tests. Api, Baplie, Berthing and Access tests
  pass.
