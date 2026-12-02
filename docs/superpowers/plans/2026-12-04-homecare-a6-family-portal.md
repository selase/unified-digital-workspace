# Home Care A6: Family portal (design and plan, 2 Dec 2026)

Status: built on the owner's instruction "Finish A6" (2 Dec 2026). The privacy choices below are mine and deliberately conservative; the owner can widen them. Part of `docs/superpowers/plans/2026-11-21-care-operations-and-payroll.md`. Reuses the sign-in pattern of the Memberships portal (`PortalLinkService`, `PortalLinkMail`).

## Intent
A named family member can see when care visits are planned and whether they happened, and pay the invoice if they are the payer, without a password and without seeing anything clinical.

## Choices made
- **Who can sign in:** a client contact marked "may receive updates" who has an email address, for a client whose Beneficiaries record has valid consent (given, not withdrawn, not anonymised), whose status is not ended, in an organisation with Home Care switched on. All of that is re-checked on every page, so removing the contact or withdrawing consent cuts access at once.
- **How:** they ask for a link on `/family/{organisation}`, it is emailed to the address on file (the same answer is shown whether or not the address is known), it works once, and opens an 8-hour session limited to that one contact and client. Requests are rate limited and a hidden field catches bots.
- **What they see:** the client's first name; visits for the next 14 days and the last 30 days with date, time, visit type, the caregiver's first name (or "to be confirmed"), and a plain status (planned, completed with in and out times, not completed, cancelled); for completed visits, the titles of the care tasks done. Nothing else.
- **What they never see:** notes, incidents, locations, door codes, phone numbers, caregiver surnames, assessments, care plans, review decisions or pay.
- **Invoices:** shown only when the signed-in contact's email is the same as the client's Finance billing contact: sent, part-paid and paid invoices (number, date, total, status) with the online payment link when payment is available. Drafts and voided invoices are never shown.
- **Audit:** every sign-in and every page view is written to the client's Beneficiaries access log with the contact's name.
- **Staff:** the client page shows, per contact, whether they can use the portal (or what is missing), and the sign-in address to share.

## Non-goals
Visit notes for families, photos, messaging, approving or changing visits, several clients per sign-in, SMS links, a separate password login.

## Tasks
1. `FamilyPortal` service (eligibility, what to show), public routes and controller, views, provider wiring, staff status on the client page.
2. Tests: eligibility rules, same answer for unknown addresses, single-use link, tenant and client isolation, what is and is not shown, invoice matching, revocation, audit, staff status.
3. Regression, build, browser check, certify, push and deploy (owner has asked for deployment).
