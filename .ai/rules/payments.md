---
paths:
  - 'app/Http/Controllers/Payments/**'
---

# Payments

## The unsigned public payment return must require its key before linking to an invoice
Gateways append query values, so public.pay.return can't be signed. It carries `key` (PublicPaymentController::returnKey). Without that check, walking invoice ids yields a signed link to every agency's invoices. Never mint a signed URL from an unauthenticated request without proof it came from a signed step.
