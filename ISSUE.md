# Fix Existing Bugs, Clean Up Database, and Improve Subscription Plan Modules

Please review the existing application and implement the following bug fixes,
improvements, and new features.

## 1. Bug Fixes and Seeder Improvements

### A. Automatically Seed New Permissions

- When new permissions are added during development, ensure they are
  automatically created during production deployment.
- Update the deployment process to run the required permission seeders.
- Ensure seeders are safe to run multiple times without creating duplicate
  permissions.
- Do not reset or overwrite existing tenant permissions unnecessarily.

### B. Super Admin Default Seeder

- Ensure the Super Admin account is always created through the default database
  seeder.
- When running migrations and seeders, the Super Admin account must be available
  in the Admin Portal.
- If the Super Admin already exists, do not create another account.
- Avoid overwriting existing Super Admin credentials or important account
  information.

### C. Review and Clean Up Existing Seeders

- Review all existing database seeders.
- Identify which seeders are actually required in production.
- Keep only essential production seeders, such as:
  - Super Admin account.
  - System permissions and roles.
  - Required default system settings.
  - Other essential reference data.
- Remove unnecessary development, demo, testing, and unwanted seeders from the
  production deployment process.
- Do not seed demo tenants, sample customers, or unnecessary sample records in
  production.

## 2. Database Migration and Cleanup Strategy

We are still in the early development stage, so I want to clean up unnecessary
legacy code and database structures.

### A. Review Existing Migrations

- Review all existing migrations and identify outdated, duplicate, unnecessary,
  or legacy migrations.
- Identify all current database tables, columns, relationships, and indexes.
- Keep only the migrations and database structures required by the current
  application.
- Remove unnecessary legacy migration files and related code where safe.
- Ensure all newly added tables, columns, indexes, and relationships have proper
  migrations.

### B. Migration and Deployment

- Always run the required database migrations during production deployment.
- Ensure new tables and database changes are applied automatically.
- Run essential seeders after migrations.
- Use the appropriate migration and seeding commands in the deployment workflow.
- Make sure deployment does not fail because a seeder attempts to insert
  duplicate records.

### C. Database Cleanup — Important

First, inspect the current database and recommend the safest cleanup approach.

We have two possible approaches:

1. **Complete Cleanup:** Remove existing development records and rebuild the
   database using clean migrations and essential seeders.
2. **Preserve Existing Data:** Keep existing records and apply only the
   necessary migrations and cleanup.

Since we are still developing, I prefer a clean database structure without
unnecessary legacy code.

However, do not automatically delete production data or reset the database
without checking the environment and confirming the appropriate approach.

## 3. File and Media Cleanup

Fix the existing issue where deleting or updating uploaded files does not remove
the previous physical files from storage.

Apply this to company logos, favicons, profile images, documents, and other
uploaded files.

### Expected Behaviour

**When deleting a file:**

- Delete its database reference where appropriate.
- Delete the actual physical file from the configured storage disk.
- Ensure no unnecessary orphaned files remain.

**When updating a file:**

- Upload and save the new file successfully.
- Update the database reference.
- Delete the old physical file after the new file has been saved successfully.

**Important:**

- Handle files stored on both public and private storage disks.
- Do not delete files that are still referenced by other records.
- Handle missing files gracefully without throwing unnecessary errors.
- Avoid deleting the old file if uploading or saving the replacement fails.

## 4. New Feature: Tenant Subscription Plan Modules

Subscription plan editing page:

http://localhost:8000/admin/subscription-plans/1/edit

Improve the existing **Features** section to allow Super Admin to control which
modules each tenant can access through their subscription plan.

Each subscription plan should have its own configurable module availability.

### Add These Modules

- Reviews
- Manual Payments
- Audit Logs
- Staff
- Staff Roles & Permissions
- Waitlists
- Subscribers
- Services
- Campaigns
- Campaign Templates

Also, inspect the entire application and identify any other important existing
modules that should be controlled by subscription plans.

Do not create duplicate modules if equivalent functionality already exists.

## 5. Apply Subscription Restrictions Across the Application

The enabled modules in a tenant's subscription plan must determine which
features are accessible.

Apply these restrictions consistently across:

- Tenant Admin Panel.
- Staff Panel.
- Customer Portal.
- Navigation menus.
- Dashboard widgets.
- Create, edit, view, and delete actions.
- Backend routes and API endpoints.

### Example: Campaigns and Campaign Templates

If the Campaigns module is disabled:

- Hide Campaigns from tenant navigation.
- Hide Campaign Templates from tenant navigation.
- Hide the Create Campaign Template button.
- Prevent users from creating, editing, or deleting campaign templates.
- Block direct URL access.
- Block related API requests.

If a user directly opens the Campaign Templates page, display this message:

"Campaign Templates are not available in your current subscription plan. Please
contact your administrator to enable this feature."

### Module Dependencies

- Campaign Templates must depend on the Campaigns module.
- If Campaigns are disabled, Campaign Templates must automatically become
  unavailable.
- Prevent dependent modules from being enabled when their required parent module
  is disabled.
- Review other module dependencies and implement the same logic wherever
  necessary.

## 6. Important Development Requirements

- Apply all validations on both frontend and backend.
- Never rely only on hiding buttons or navigation items for subscription
  restrictions.
- Enforce restrictions through backend middleware, policies, or the existing
  authorization architecture.
- Ensure direct URLs and API requests cannot bypass subscription restrictions.
- Keep subscription-plan restrictions separate from user roles and permissions.
- A user must have the required user permission AND the tenant's subscription
  plan must allow the module.
- Existing tenant data must remain safe unless cleanup is explicitly approved.
- Follow existing database naming conventions and application architecture.
- Avoid unnecessary database tables, duplicate logic, and legacy compatibility
  code.
- Write proper automated tests for permissions, subscription restrictions,
  migrations, and file cleanup.

## 7. Final Review and Testing

Before completing the task:

1. Review all existing migrations and seeders.
2. Review the current permission and role management system.
3. Review the subscription plan implementation.
4. Identify all existing application modules and their dependencies.
5. Implement the required changes using reusable code.
6. Test the Super Admin and tenant workflows.
7. Test enabled and disabled subscription modules.
8. Test file upload, replacement, and deletion.
9. Verify production deployment migrations and seeders.
10. Remove unnecessary legacy code only after confirming it is no longer
    required.

**Final Goal:** Have a clean and maintainable database structure, reliable
production migrations and seeders, proper file storage cleanup, and a fully
functional subscription-based module restriction system.

**Important:** Do not make assumptions about existing architecture. First
inspect the current implementation, then make the necessary changes. Avoid
breaking existing functionality or deleting important data.
