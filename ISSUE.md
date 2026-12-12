# Campaign, Review & Lead Module – Development Requirements

Please review and improve the existing application by implementing the following
requirements for the Campaign, Review, and Lead modules.

**Important Development Rules:**

1. All validation rules MUST be implemented in both frontend and backend logic.
2. If database fields need to be modified, update the existing tables using
   proper naming conventions.
3. Do not retain unnecessary legacy fields or create duplicate fields to support
   new functionality.
4. Before modifying database structures, inspect existing migrations, models,
   relationships, and data dependencies.
5. Preserve existing records and relationships during database modifications.
6. Follow the existing Laravel, Filament, Livewire, PostgreSQL, and multi-tenant
   architecture.
7. Maintain proper permissions, tenant isolation, API security, and data
   integrity.

---

# 1. Campaign Module

## 1.1 Subscriber Management

Create a separate database table for managing campaign subscribers.

Suggested table name: `subscribers`

Fields:

- `id`
- `tenant_id` (if required by the existing multi-tenant architecture)
- `full_name`
- `email` (required)
- `country` (nullable)
- `phone_number` (nullable)
- `status` (active, unsubscribed, inactive)
- `subscribed_at`
- `unsubscribed_at` (nullable)
- `created_at`
- `updated_at`

Requirements:

- Email must be unique within the appropriate tenant scope.
- Validate email format.
- Full name should have an appropriate maximum character limit.
- Phone number should support international formats.
- Country should use the existing shared country dropdown where available.
- Subscribers must be manageable from the Admin Panel.
- Allow administrators to view, search, filter, edit, activate, and deactivate
  subscribers.
- Prevent duplicate subscriber records.
- Maintain subscriber subscription status and history appropriately.

## 1.2 Public Subscriber API

Build a secure public API endpoint that allows the frontend website to submit
subscription forms.

Example endpoint:

`POST /api/v1/subscribers`

Request fields:

- Full Name
- Email (required)
- Country
- Phone Number

Requirements:

1. Accept subscription data from the public website.
2. Validate all incoming data on the backend.
3. Return appropriate success and validation responses.
4. Prevent duplicate subscriptions.
5. Handle existing unsubscribed email addresses according to a defined
   resubscription policy.
6. Implement rate limiting to prevent spam and abuse.
7. Use appropriate CORS configuration.
8. Never expose internal subscriber records or sensitive information through
   public endpoints.
9. Maintain tenant isolation where applicable.
10. Ensure API responses follow the existing API response conventions.

The frontend should receive a clear success or error response after submission.

## 1.3 Subscription Confirmation Email

After successful subscription:

- Automatically send a thank-you/confirmation email.
- Use the existing email configuration and notification architecture.
- Include the subscriber's name where available.
- Include a clear explanation of what they subscribed to.
- Include an unsubscribe link.
- Use a professional, responsive email template.
- Queue email delivery where appropriate.

Do not send duplicate confirmation emails unnecessarily.

## 1.4 Unsubscribe Functionality and API

Implement an unsubscribe feature with a secure public unsubscribe endpoint.

Example:

`GET /api/v1/subscribers/unsubscribe/{token}`

Requirements:

- Generate a secure, unique unsubscribe token.
- Do not expose internal subscriber IDs or email addresses in unsubscribe URLs.
- Allow subscribers to unsubscribe without logging into an account.
- Update subscriber status to `unsubscribed`.
- Record the unsubscribe date.
- Make the unsubscribe process simple and accessible.
- Return a clear confirmation response.
- Prevent unsubscribed users from receiving future marketing campaigns.
- Support secure resubscription according to the defined subscription policy.

The unsubscribe functionality should be available through both the website and
API.

## 1.5 Import and Export

Implement subscriber import and export functionality.

**Import:**

- Support CSV and Excel files.
- Provide a sample import template.
- Validate email addresses and other fields.
- Detect duplicate email addresses.
- Provide a clear import summary.
- Show successfully imported, skipped, and failed records.
- Display row-level validation errors.
- Allow administrators to download failed records for correction.

**Export:**

- Support CSV and Excel exports.
- Allow exporting all subscribers or filtered results.
- Support filtering by status, country, and subscription date.
- Exclude sensitive internal fields and unsubscribe tokens.

Ensure import and export operations respect tenant permissions.

---

# 2. Review Management Module

Improve the existing Review Module and introduce functionality for
administrators to request customer reviews.

## 2.1 Custom Review Request

Allow administrators to send review invitations to customers.

Requirements:

- Select one customer or multiple customers.
- Search customers by name or email.
- Allow filtering customers by completed bookings or trips.
- Select individual customers using checkboxes.
- Support bulk selection where appropriate.
- Send review invitation emails to selected customers.
- Include a unique public review submission link.
- Track invitation status and sending date.
- Prevent unnecessary duplicate invitations.

The administrator should be able to select customers manually rather than
sending invitations to all customers.

## 2.2 Review Invitation Email

Create a professional review invitation email template.

Include:

- Customer name.
- Trip/package name.
- A short personalized review request.
- Public review submission link.
- Company branding.

The email should direct the customer to the public review page.

## 2.3 Public Review Sharing Links

Implement public review links that can be shared with customers.

Requirements:

1. Generate a public review URL.
2. Allow customers to open the link without logging into the Admin Panel.
3. Display the appropriate review submission form.
4. Associate the review with the relevant customer and completed booking where
   possible.
5. Validate submitted reviews on the backend.
6. Prevent unauthorized review modifications.
7. Support review moderation and approval by administrators.

Keep public review links secure and avoid exposing internal customer or booking
IDs.

## 2.4 Customer Portal – Review Section

Add a dedicated Reviews section to the Customer Dashboard.

Requirements:

- Display available review opportunities for completed trips.
- Show the relevant package/trip name.
- Display review status, such as Pending, Submitted, or Approved.
- Provide a button to submit a review.
- When customers click the review option, show all eligible completed trips.
- Allow customers to select the trip they want to review.
- Provide access to previously submitted reviews.
- Do not allow customers to submit duplicate reviews for the same booking unless
  explicitly permitted by the review policy.

Only eligible completed trips should appear in the review submission list.

## 2.5 Review Management and Moderation

Administrators should be able to:

- View all reviews.
- Filter by customer, package, rating, and status.
- Approve or reject reviews.
- View review submission dates.
- Manage review visibility on the public website.
- Track review invitations and responses.
- Identify customers who have not yet submitted a review.

Ensure review records remain associated with the correct customer, booking, and
package.

---

# 3. Lead Module – Customer Account Creation Logic

Review and improve the existing Lead Module, especially the relationship between
leads and customer accounts.

## 3.1 Do Not Automatically Create Customer Accounts from Leads

Currently, when a lead is created through the public API, the system should not
automatically create a customer account in the customers table.

Change this behaviour.

Requirements:

- API lead creation should create only a Lead record.
- Do not create a customer account at the lead creation stage.
- Do not automatically generate customer login credentials.
- Do not create unnecessary customer records from enquiries.
- Maintain lead information independently until the lead converts into a
  booking.

This is important for security, database cleanliness, and proper customer
account management.

## 3.2 Match Existing Customer by Email

When a lead is created, check whether its email address already exists in the
customer table.

**If the email already exists:**

- Link the lead to the existing customer record.
- Do not create another customer account.
- Maintain the existing customer information.
- Preserve the relationship between the lead and the existing customer.

**If the email does not exist:**

- Keep the lead independent.
- Do not create a customer record yet.
- Create the customer account only when the lead converts into a booking.

Email matching should be performed using normalized email addresses and
appropriate tenant scope.

## 3.3 Lead Conversion to Booking

When an administrator converts a lead into a booking:

1. Check whether a customer with the same normalized email already exists.
2. If a customer exists, link the booking and lead to that existing customer.
3. If no customer exists, create a new customer account.
4. Link the new customer to the lead and booking.
5. Preserve all existing lead information.
6. Avoid creating duplicate customer accounts.
7. Maintain the complete lead-to-customer-to-booking relationship.

## 3.4 Existing Customer Can Book Multiple Trips

A customer must be able to book multiple trips using the same customer account.

Requirements:

- One customer can have multiple leads.
- One customer can have multiple bookings.
- A customer can enquire about different packages.
- A customer can convert multiple leads into separate bookings.
- Do not create a new customer account for every new booking.
- Maintain booking history under the same customer profile.
- Display all associated bookings in the Customer Dashboard.

Suggested relationship:

`Customer → Multiple Leads`

`Customer → Multiple Bookings`

`Lead → Optional Customer`

`Booking → Customer`

Ensure the relationships follow the existing database architecture.

---

# 4. Database and Architecture Requirements

Before implementing these changes, inspect the existing database and identify
reusable tables, fields, relationships, and services.

Requirements:

- Follow consistent Laravel naming conventions.
- Use appropriate foreign keys and indexes.
- Add unique constraints where necessary.
- Avoid duplicate columns and redundant tables.
- Update existing fields instead of retaining unnecessary legacy fields.
- Use migrations to modify database structures.
- Preserve existing data during migrations.
- Maintain tenant-aware relationships and queries.
- Implement appropriate deletion and retention policies.
- Use database transactions for lead conversion and booking creation.
- Ensure concurrent lead conversions cannot create duplicate customer accounts.

Do not remove or rename existing database fields blindly. First identify their
usage across the application and migrate existing data safely before removing
obsolete fields.

---

# 5. Security and Validation Requirements

All validation rules MUST be implemented on both frontend and backend.

Pay particular attention to:

- Email format and normalization.
- Duplicate subscriber prevention.
- Subscriber status validation.
- Secure unsubscribe tokens.
- Public API rate limiting.
- API request validation.
- Review submission eligibility.
- Duplicate review prevention.
- Review invitation authorization.
- Customer ownership verification.
- Lead-to-customer matching.
- Tenant-level data isolation.
- Customer account creation permissions.
- Secure file import validation.
- Protection against unauthorized access to customer and booking records.

Never rely only on frontend validation.

---

# 6. Testing and Verification

After implementation, test the complete workflows.

**Campaign Module**

- Create subscribers from Admin Panel.
- Submit subscriptions through the public API.
- Verify duplicate email handling.
- Verify thank-you emails.
- Test unsubscribe functionality.
- Test resubscription.
- Test CSV/Excel import and export.
- Confirm unsubscribed subscribers are excluded from campaigns.

**Review Module**

- Send invitations to one customer.
- Send invitations to multiple customers.
- Verify invitation emails and public links.
- Submit reviews from public links.
- Check eligible completed trips in Customer Dashboard.
- Verify review moderation.
- Test duplicate review prevention.

**Lead Module**

- Create a lead through the public API.
- Verify no customer account is created automatically.
- Create a lead using an existing customer's email.
- Verify the lead links to the existing customer.
- Convert a new lead into a booking.
- Verify a new customer is created only when necessary.
- Convert another lead using the same customer email.
- Verify the existing customer is reused.
- Confirm one customer can have multiple bookings.

---

# 7. Final Deliverables

After implementation, provide:

1. Summary of completed functionality.
2. List of modified and newly created files.
3. Database migrations and schema changes.
4. API endpoints and request/response examples.
5. Email templates and notification changes.
6. Frontend and backend validation rules.
7. Updated model relationships.
8. Security and permission changes.
9. Automated test results.
10. Any remaining issues or recommendations.

**Final instruction:** Implement these changes using the existing application
architecture. Do not unnecessarily rewrite existing modules, duplicate business
logic, or introduce unrelated functionality. Prioritize security,
maintainability, data integrity, and consistency across the Admin Panel, Public
Website, API, and Customer Portal.

Note: we have alrey all modue exist so pelase first check exiting code and
module: and don't take legacy code in our system like don't crate migration file
udpate in same table if you need add new fields etc.
