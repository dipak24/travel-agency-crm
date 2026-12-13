---
paths:
  - 'app/Services/PublicInquiry.php,app/Services/LeadConversion.php,app/Models/Lead.php'
---

# Models

## Leads are not customers until converted
Inquiry and waitlist submissions create a lead only (contact details live on the lead), never a Customer. LeadConversion links by lowercased email, else creates the customer. Only real purchases (online booking, gift voucher) use PublicInquiry::resolveCustomer().
