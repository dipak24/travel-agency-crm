---
paths:
  - 'app/Notifications/**,app/Services/Mail/**'
---

# Notifications Services Mail

## Mail with secrets or attachments implements UnstoredEmail
TenantMailer writes every send to communication_logs, body included, so failed mail can be resent. A notification carrying a password/account/verification link or an attachment must implement App\Contracts\UnstoredEmail so its body is never stored.
