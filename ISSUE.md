# Feature: Implement Flexible Partial Payment Options in the Invoice Module

## Objective

Previously, I requested payment percentage options such as 50%, 25%, 10%, etc.
However, these options are not currently displayed when a customer opens the
invoice payment link.

Please investigate and properly implement this functionality.

**My preferred approach is to move all payment selection functionality from the
Booking page to the Invoice page.**

The Invoice module should become the central place for managing payment amounts,
payment plans, payment history, and outstanding balances.

## 1. First: Investigate the Existing Implementation

Before writing or modifying any code, carefully inspect the existing
application.

Review the following:

- Booking creation and booking details pages.
- Booking payment options and percentage selection logic.
- Invoice creation and invoice details pages.
- Invoice generation and payment link functionality.
- Public customer payment page.
- Payment processing and callback logic.
- Existing payment, invoice, transaction, and booking database relationships.
- Existing tax and bank charge calculations.
- Frontend and backend validation rules.

Use the existing payment URL as a reference for investigating the public payment
interface:

http://demo-travel.localhost:8000/pay/5?expires=1798297883&signature=d7ae80834939209d65232c24ee96ea3bdda933bf1e4c4790c5110b0252e2e610

Identify why the previously implemented percentage payment options are not
appearing on the customer payment page.

Do not start coding until you understand the complete existing payment workflow.

## 2. Remove Payment Selection from the Booking Page

I want to simplify the Booking module.

- Remove the payment percentage selection interface from the Booking page.
- Do not remove existing booking payment records or historical transactions.
- Preserve all booking and invoice relationships.
- Keep the booking page focused on booking and traveler management.
- Ensure existing bookings continue working without data loss.

All payment amount selection should be managed through the Invoice module.

## 3. Add Payment Options to the Invoice Page

Add a dedicated section named **Payment Options** to the Invoice
creation/editing and invoice details pages.

Tenant Admin should be able to configure how much a customer can pay when
sending the invoice payment link.

Support the following options:

### A. Percentage-based payment options

Allow Tenant Admin to enable predefined payment percentages, for example:

- 10% of the invoice amount.
- 25% of the invoice amount.
- 50% of the invoice amount.
- 75% of the invoice amount.
- 100% (Pay in Full).

These percentages should be configurable rather than hardcoded. we have already
configure in under the website moduole, please check this:

### B. Custom payment amount (Disabled it dont need)

Allow Tenant Admin to enable or disable customer-entered payment amounts.

When enabled, customers can enter a custom amount, subject to the configured
minimum payment and remaining balance.

### C. Payment option configuration

Provide controls for:

- Enable/disable partial payments.
- Select available percentage options.
- Enable/disable custom payment amounts.
- Set a minimum payment amount or percentage.
- Allow full payment.
- Set payment due dates where supported.

The Tenant Admin should be able to configure these options before generating or
sending the payment link.

## 4. Customer-facing Invoice Payment Page

When a customer opens the payment link, display a clean, responsive invoice
payment interface.

At the top, clearly show:

- Invoice number.
- Booking reference.
- Customer name.
- Invoice date.
- Due date.
- Invoice total.
- Previously paid amount.
- Remaining balance.
- Current invoice status.

### Payment summary

Display the following financial breakdown:

| Description             |                                  Amount |
| ----------------------- | --------------------------------------: |
| Original Invoice Total  |                       Calculated amount |
| Previously Paid         |              Actual successful payments |
| Remaining Balance       | Invoice total minus successful payments |
| Selected Payment Amount |                      Customer selection |
| Applicable Tax          |                       Calculated amount |
| Bank/Payment Charges    |                       Calculated amount |
| Total Payable Now       |                 Final calculated amount |

Ensure that previously paid amounts are never included again in the current
payment amount.

### Payment selection interface

Display only the payment options enabled by the Tenant Admin.

Example:

- Pay 10%
- Pay 25%
- Pay 50%
- Pay 75%
- Pay Full Amount

When a customer selects a percentage, automatically calculate the amount based
on the outstanding balance, not the original invoice total.

For example:

Invoice Total: $2,000 Previously Paid: $500 Remaining Balance: $1,500

If the customer selects:

- 10% = $150
- 25% = $375
- 50% = $750
- 75% = $1,125
- Full Payment = $1,500

Update the payment summary immediately when the customer changes the selection.

## 5. Taxes and Bank Charges

Review the existing tax and bank/payment charge implementation before changing
anything.

Requirements:

- Apply existing tax rules consistently.
- Calculate payment processing charges according to the configured payment
  gateway or payment method.
- Clearly show applicable taxes and charges separately.
- Avoid applying the same tax or charge twice.
- Clearly distinguish invoice-level taxes from payment-specific charges.
- Calculate the final payable amount accurately on the backend.
- Do not allow customers to manipulate charges or payment totals through
  frontend requests.

Make sure all calculations use the correct currency precision and rounding
rules.

## 6. Tenant Admin: Sending Payment Links

When Tenant Admin sends an invoice payment link, provide a clear payment
configuration section.

The Admin should be able to:

1. Select the percentage options available to the customer.
2. Enable or disable custom payment amounts.
3. Set a minimum payment requirement.
4. Enable full payment.
5. Review the calculated payment options.
6. Preview the customer-facing payment page.
7. Send the payment link.

The selected configuration must be saved and associated with the correct invoice
and payment link.

**Important:** Once a payment link is sent, its payment configuration should
remain consistent. If the Admin needs to change the available options, provide a
controlled update process and ensure previously generated links behave
correctly.

## 7. Payment History and Invoice Status

The Invoice details page must display a complete payment history.

Show:

- Payment reference.
- Payment date.
- Payment method.
- Payment amount.
- Tax and charges.
- Payment status.
- Transaction reference.

Support multiple payments against one invoice.

Invoice status should update automatically:

- Draft
- Sent
- Unpaid
- Partially Paid
- Paid
- Overdue
- Cancelled

Only successfully completed payments should reduce the outstanding invoice
balance.

Pending, failed, cancelled, and refunded transactions must be handled correctly.

## 8. Database and Backend Requirements

Before modifying the database:

- Review the existing migrations, models, relationships, and database structure.
- Reuse existing payment and invoice tables wherever appropriate.
- Do not introduce duplicate fields or unnecessary tables.
- If additional fields or tables are necessary, use clear Laravel naming
  conventions and updatein original table don't create the migration file.
- Do not retain obsolete legacy fields only keep required fiels.
- Implement proper tenant isolation.
- Ensure invoice payment configurations cannot be accessed across tenants.

All business rules and calculations must be enforced on the backend.

Never trust frontend-submitted payment amounts, percentages, taxes, charges, or
invoice balances.

## 9. Validation and Security

Implement frontend and backend validation consistently.

Validate:

- Selected percentage is enabled for the invoice.
- Custom amount is permitted.
- Payment amount meets the minimum requirement.
- Payment amount does not exceed the remaining balance.
- Invoice is eligible for payment.
- Payment link is valid and has not expired.
- Payment belongs to the correct invoice and tenant.
- Payment cannot be processed twice.

Use database transactions and appropriate locking/idempotency protection to
prevent duplicate or concurrent payment processing.

Preserve secure signed payment links.

## 10. Testing Requirements

Before considering this feature complete, test the entire workflow.

### Scenario 1: New invoice

- Create an invoice for $2,000.
- Enable 10%, 25%, 50%, 75%, and full payment.
- Send the payment link.
- Verify that all configured options appear.

### Scenario 2: Existing partial payment

- Invoice total: $2,000.
- Previously paid: $500.
- Verify remaining balance: $1,500.
- Verify percentage options calculate against $1,500.

### Scenario 3: Multiple partial payments

- Make an initial partial payment.
- Reopen the same invoice link.
- Verify the updated remaining balance.
- Make another payment.
- Verify the payment history and invoice status.

### Scenario 4: Custom amount

- Enable custom payment.
- Test valid and invalid amounts.
- Verify minimum payment and outstanding balance restrictions.

### Scenario 5: Taxes and bank charges

- Verify calculations for different payment amounts.
- Confirm no duplicate taxes or charges.
- Verify backend calculations match the customer-facing summary.

### Scenario 6: Security and tenant isolation

- Test expired payment links.
- Test invalid amounts and disabled percentages.
- Test duplicate payment submissions.
- Test concurrent payment attempts.
- Test cross-tenant invoice access.

### Scenario 7: Regression testing

- Verify existing bookings and invoices.
- Verify existing payment records.
- Verify invoice PDF generation.
- Verify payment notifications and receipts.
- Verify existing booking-to-invoice workflows.

## 11. UI/UX Consistency

Keep the design consistent across:

- Invoice creation page.
- Invoice editing page.
- Invoice details page.
- Send payment link interface.
- Public customer payment page.

Use the existing Filament components and application design system.

The customer-facing page should be mobile-friendly, easy to understand, and
professionally designed.

Avoid unnecessary interface complexity.

## 12. Final Implementation Instructions

Follow this development sequence:

1. Audit the existing Booking, Invoice, and Payment modules.
2. Document the current workflow and identify the missing functionality.
3. Propose the required implementation and database changes.
4. Implement the changes after understanding existing dependencies.
5. Remove the obsolete Booking page payment selection interface.
6. Implement configurable payment options in the Invoice module.
7. Update the public customer payment page.
8. Implement accurate payment, tax, and charge calculations.
9. Run automated tests and manual workflow verification.
10. Fix all issues before marking the task complete.

**Important development rules:**

- Do not start coding before completing the investigation.
- Do not break existing booking or invoice functionality.
- Do not duplicate existing payment logic.
- Apply every validation rule on both frontend and backend.
- Maintain tenant isolation and payment security.
- Do not modify unrelated modules.
- Follow existing Laravel, Filament, and project architecture conventions.

At the end, provide a summary of:

- What was changed.
- Which database changes were made.
- Which existing components were reused.
- Which booking page elements were removed.
- How the new invoice payment workflow works.
- Which automated and manual tests passed.
- Any remaining limitations or issues.

Note: we have already partial payment setup fiels so pelase keep single place so
that easily controll. and we have a gift card and promo code features as well so
please considder to payment calculation: promo code alwasy apply to total amount
not for partal amount gift card as a payment methods not a discount:

and bank message sercher and other refund policy is shwoing properlyy
