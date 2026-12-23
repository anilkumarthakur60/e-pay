# NCHL NPI (National Payments Interface)

**There is no driver.** NPI is for transfers and payouts, so the unverified `npi` checkout driver was removed before 1.0. To collect payments use [connectIPS](connectips.md) or [NepalPay QR](nepalpayqr.md).

## What NPI really is

The official NPI specification is public on NCHL's developer portal (checked 2026-10):

| Page | URL |
|---|---|
| API specifications | https://npidoc.connectips.com/docs/NPI/NPI_Specification/api_specifications |
| Security / OAuth 2.0 | https://npidoc.connectips.com/docs/NPI/NPI_Specification/security_features |
| Response codes | https://npidoc.connectips.com/docs/NPI/NPI_Specification/handling_of_response_codes |
| Request to Pay (event / e-mandate) | https://npidoc.connectips.com/docs/NPI/NPI_Specification/request_to_pay |

It is a **member fund-transfer / payout API** for banks, PSPs and corporates connected to NCHL over a layer-2 VPN:

- **Auth:** OAuth 2.0 — `POST /oauth/token` with Basic client credentials and `grant_type=password` (returns a refresh token), then `grant_type=refresh_token` for ~300 s access tokens; resource calls send `Authorization: Bearer`.
- **Endpoints:** `POST /api/postcipsbatch` (real-time connectIPS transfer), `POST /api/postnchlipsbatch` (non-real-time), `/api/getcipstxnbyinstructionid`, `/api/getcipstxnlistbybatchid`, `/api/validatebankaccount`, `/api/account/balance`, bank/branch lists, etc.
- **Body:** `{cipsBatchDetail: {batchId, batchAmount, batchCount, batchCrncy, categoryPurpose, debtorAgent, debtorBranch, debtorName, debtorAccount, ...}, cipsTransactionDetailList: [{instructionId, endToEndId, amount, purpose, creditorAgent, creditorBranch, creditorName, creditorAccount, ...}], token}`.
- **Token:** `base64(SHA256withRSA("batchId,debtorAgent,debtorBranch,debtorAccount,batchAmount,batchCrncy,instructionId,creditorAgent,creditorBranch,creditorAccount,amount,<userId>"))` signed with the member PFX (comma-joined, order differs per spec).
- **Amounts:** NPR with two decimals (BigDecimal), not paisa. Limits: 2 million off-us / 200 million on-us per real-time transaction.
- **Statuses:** `debitStatus` `000` success, `999` timeout, `1000` rejected, `1001` bank unreachable, `ENTR` in progress; `creditStatus` `000`, `999`, `DEFER` = success, `1000` rejected; non-real-time `ACTC/ACSP/ACSC/RJCT`. Technical: `E001` invalid IP, `E003` invalid token, `E004` invalid account, `E007` validation failed, `99` duplicate batch, `E021` timeout, `E999` error.
- "Request to Pay" exists (event-based and e-mandate) but is specified for participants (payer/payee agents), not for merchants, and gives no hosts.

**There is no public "payment/init → hosted page" merchant-collection API in NPI.** Merchant collection on NCHL rails is connectIPS (`connectips.md`) and NEPALPAY QR (`nepalpayqr.md`). If you need payouts/refund-by-transfer, that is a different contract (not `PaymentGateway`) and would be a new driver built on the spec above.
