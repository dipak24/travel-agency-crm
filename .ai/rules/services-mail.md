---
paths:
  - 'app/Services/Subscriptions.php,app/Models/Subscriber.php,app/Services/Mail/CampaignSender.php'
---

# Services Mail

## Opt-out is only undone by the address owner
email_unsubscribes is the one suppression list. Change subscriber status only through Subscriptions. Public forms, imports and staff never reactivate an unsubscribed address; only the emailed confirm link does. The subscribe API answers the same for every address.
