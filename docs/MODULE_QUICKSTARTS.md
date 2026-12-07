# Workspace module quickstarts

Verified against the local source on 20 October 2026. This guide describes implemented web workflows; availability in your workspace depends on enabled modules, permissions, configuration and the version installed. It is not a package catalogue or a promise that every module is included. Ask your workspace administrator which modules are available.

## Getting started: your workspace and account

1. Open your organisation's workspace address and sign in using the account supplied by your administrator. Complete any prompted account verification or two-factor challenge.
2. If the onboarding wizard appears, complete the branding details and finish setup. Administrators can review organisation settings afterwards.
3. Open Dashboard for the workspace overview. Use the navigation to open enabled modules; use links in the application to open individual records rather than guessing their addresses.
4. Open **Help → Module Help** for this guide. Module home screens also show a **Module quickstarts** link, including when you have no records yet.
5. Administrators: open Users to add colleagues and assign appropriate roles. Use Roles to review permissions. An employee record in HRMS and a sign-in account are separate records; link them where needed.
6. Before inviting a whole team, check that a colleague with the intended role can open the required module and perform their task. A view permission does not necessarily allow creation, approval, export or management.

**Module setup:** an administrator with `core.settings.manage` can use Modules to enable an available module. Enable any dependency requested by the catalogue first. Several modules explicitly depend on Core; the organisation-specific Thyroid site extension depends on CMS Core. Enabling a module must also finish its database setup. If setup fails, ask support to investigate before using the module. Disabling a module can be blocked while another enabled module depends on it.

**Permissions:** role membership, module permissions, organisation membership, departmental audience and record ownership can all affect access. Org Admin and Org Superadmin are administrative roles, but do not assume a role label bypasses every record-level restriction. Ask an administrator to check the actual assigned permissions if access fails. Do not grant platform-wide administrator access as a workaround.

**Connected features:** enable and configure each participating module. Reports needs its source module and source-data permission; Workflow Automation needs a real event from its source module; facilities/vendor and real-estate/vendor tasks need Vendor Marketplace. The intranet's CMS news and controlled-document panels need the corresponding content modules and visible published content. Not all of these practical dependencies are declared as catalogue dependencies.

**Payments and notifications:** administrators must configure the appropriate payment provider before gateway checkout can work. A pending payment is not a confirmed payment. Notification delivery can depend on background processing and delivery configuration; ask support if processing stalls. This guide does not specify subscription prices, usage rates, tax treatment or backup guarantees.

_Source: `routes/subdomain.php`; `app/Http/Controllers/Admin/OnboardingController.php`; `app/Http/Controllers/Tenant/{UserController,RoleController,ModuleCatalogController}.php`; `app/Services/ModuleManager.php`; module `Config/module.php` files._

## 1. CMS Core: publish website content

1. Open CMS, then Posts, and create a post or page with a title and content. Choose the audience carefully: internal content is not intended for the public website.
2. Save a draft, review it, then publish with the appropriate permission. The page editor supports content blocks. Upload assets through Media and use Categories and Tags to organise content.
3. Use Menus to connect published content to navigation. Check the resulting page through the website link appropriate to your workspace. Archive content that should no longer be current.

**Limits:** publishing does not itself configure a custom domain or install an organisation-specific site design. Public presentation depends on the active theme, site module and domain routing. The Thyroid Ghana Foundation extension is an organisation-specific integration, not a general-purpose customer module.

_Source: `app/Modules/CmsCore/Routes/{web,public}.php`; `Http/Controllers/Web/{CmsPostLibraryController,CmsMediaLibraryController,CmsMenuLibraryController,CmsPublicPageController}.php`; `Views/partials/post-form.blade.php`._

## 2. CRM: move an inquiry into a client relationship

1. Open CRM and capture a walk-in or online inquiry. Record the prospect's contact details and source.
2. Open the lead, log interactions and update its status. Convert a qualified lead to a client account when appropriate.
3. Open Accounts to maintain client details and contacts. Create a deal, associate it with the account and use the pipeline or deal detail page to update its stage and activity history.

On Leads, "Import leads" loads a CSV (name, email, phone, organisation; up to 1,000 rows, existing emails skipped) and the Export buttons download leads, accounts and deals as CSV.

**Limits:** CRM records interactions and deal progress; a won deal is not proof that money has been received. Online inquiry capture depends on an implemented public form or integration.

_Source: `app/Modules/Crm/Routes/web.php`; `Http/Controllers/Web/CrmWebController.php`; `Views/{index,leads/show,accounts/show,deals/show}.blade.php`._

## 3. Document Management: control a document and its revisions

1. Open Documents and create a controlled draft with its identifying details and file where required.
2. Submit it for review. An authorised reviewer approves or returns it for revision; an authorised publisher publishes the approved document. Some creation options allow direct review or publication when permitted.
3. Readers open the published document, download the available version and acknowledge it when required. Complete an attached quiz if one has been assigned.
4. For a change, initiate revision and upload the next version. Use compliance, quiz analytics and audit screens to inspect acknowledgements and activity. Mark superseded content obsolete or archive it using the available lifecycle controls.

**Limits:** allowed transitions depend on current state and permissions. These records support your organisation's controls; they do not by themselves certify compliance with any external standard.

_Source: `app/Modules/DocumentManagement/Routes/web.php`; `Http/Controllers/Web/DocumentWebController.php`; `Views/{create,show}.blade.php`._

## 4. Memos: circulate and acknowledge correspondence

1. Open Memos and create a memorandum with its subject, body and recipients. Choose To, CC and BCC deliberately, and add attachments if needed.
2. Use the available submission/dispatch option. Open the memo to follow circulation and minutes.
3. Recipients acknowledge when required. Authorised participants can add minutes or sign using the controls shown on the detail page.

**Limits:** access and actions depend on your relationship to the memo. BCC recipients are confidential; do not manually copy their details into the memo body. An application signature is not a promise of recognition by an external signing authority.

_Source: `app/Modules/Memos/Routes/web.php`; `Http/Controllers/Web/MemoWebController.php`; `Views/{create,show}.blade.php`._

## 5. Incident Management: report, investigate and close

1. Open Incidents and create an incident with the available classification, impact and reporting details.
2. An authorised handler assigns or escalates it, records comments and creates corrective tasks. Use Tasks to follow outstanding work.
3. Record resolution details, complete the required tasks and close the incident when its state permits. Use Reports to review recorded incident activity.

**Limits:** closing a record does not establish that an external investigation or regulatory obligation has been completed. Follow your organisation's incident procedures.

_Source: `app/Modules/IncidentManagement/Routes/web.php`; `Http/Controllers/Web/{IncidentListController,IncidentTaskBoardController,IncidentReportController}.php`; `Views/{incidents,incidents-create,incidents-show,tasks,reports}.blade.php`._

## 6. Quality Monitoring: workplans, indicators and evidence

1. Open Workplans and initialise a workplan. Submit it for review; an authorised reviewer approves or rejects it.
2. Open the workplan to record updates against its available KPIs, log variances and corrective actions, and upload supporting evidence.
3. Download evidence from the workplan when permitted. Review the Alerts list and acknowledge alerts you have assessed.

**Limits:** full clinical audit authoring is not complete. Do not treat this module as a complete clinical accreditation or audit-management suite. KPI updates require indicators already available on the workplan.

_Source: `app/Modules/QualityMonitoring/Routes/web.php`; `Http/Controllers/Web/{WorkplanWebController,AlertListController}.php`; `Views/{create,show}.blade.php`; `conductor/tracks.md`._

## 7. Project Management: deliver tasks and track execution

1. Open Projects and create a project. Open its detail page to add members, milestones, tasks and risks.
2. Assign deliverables and update their status. Record time entries and maintain the project's budget and actual spend using the available controls.
3. Use stage-gate reviews when authorised. Review milestones, risk scores, logged hours and budget variance before progressing the project.

Open a task's Edit panel to read and post comments, and use "remove" beside a team member to take them off the project (the owner cannot be removed).

**Limits:** task dependencies, resource allocation, attachments and the interactive Gantt capability are API-only; there is no complete web workflow for them. Time entries and budget records do not run payroll or make payments.

_Source: `app/Modules/ProjectManagement/Routes/{web,api}.php`; `Http/Controllers/Web/ProjectWebController.php`; `Views/show.blade.php`; `conductor/tracks.md`._

## 8. HRMS Core: employee records, leave and HR reviews

1. HR administrators set up the organisation's directorates, departments, units and leadership in Departments. Create employee records and maintain dossier details such as emergency contacts, education and qualifications. Restrict sensitive personal and compensation information to the appropriate roles.
2. For leave, ensure the employee is linked to their account and the relevant leave categories, balances and holidays are configured. Submit through Leave Requests; authorised reviewers approve or reject requests.
3. Recruitment staff manage requisitions, internal posting records, candidate applications, interviews and offers. Record the offer decision and follow the supported status transitions.
4. Set up appraisal periods, templates and rating scales, then create appraisals and complete the available goals, competencies and reviews. Access depends on the participant's role and relationship to the appraisal.
5. HR staff maintain salary levels, steps and allowances, assign compensation, and submit promotions for supervisor and HR review.

**Limits:** there is no payroll processing. Attendance tracking and a public careers page (applicants can attach a CV and get a confirmation email) are included. Marking a candidate hired creates onboarding tasks, but does not automatically create their employee record; HR must create it separately. Salary structures are records, not a payroll run.

_Source: `app/Modules/HrmsCore/Routes/web.php`; `Http/Controllers/Web/Hrms{EmployeeDirectory,EmployeeDossierWeb,DepartmentDirectory,LeaveRequest,Recruitment,AppraisalWeb,SalaryWeb,PromotionWeb}Controller.php`; corresponding employee, recruitment, appraisal and salary views; `conductor/tracks.md`._

## 9. Forums: discussions and private messages

1. Open Channels and choose an accessible channel, or create one when permitted.
2. Create a thread, open it and reply. Flag content that needs moderator attention.
3. Moderators use thread pin/lock controls and inspect the moderation queue. Use Messages to compose and read direct correspondence available to your account.

**Limits:** channel visibility and moderation permissions apply. A forum thread and a private message have different audiences; choose the appropriate screen before sharing sensitive information.

_Source: `app/Modules/Forums/Routes/web.php`; `Http/Controllers/Web/{ForumChannelDirectoryController,ForumThreadWebController,ForumMessageCenterController,ForumModerationQueueController}.php`; corresponding channel/thread/message views._

## 10. Intranet: internal news, boards and events

1. Open Intranet to read visible announcements and published internal news. Use search and filters to find relevant items.
2. Open a message board to post or reply. Managers can create boards, maintain posts and pin important items.
3. Review events and RSVP as attending, tentative or declined. Event managers can create and update events.

**Limits:** departmental content requires the correct organisational membership. News and controlled-policy panels depend on CMS and Document Management content; an empty panel is not necessarily an error. Board audiences include public options: check the selected audience before posting confidential material.

_Source: `app/Modules/Intranet/Routes/web.php`; `Http/Controllers/Web/IntranetWebController.php`; `Views/index.blade.php`._

## 11. Forms & Surveys: collect and review responses

1. Open Forms and create a form, survey or poll. Set the audience and add the required fields/questions.
2. Save a draft and review the questions before publishing. Use the form's supplied response link for the intended audience; restricted forms remain subject to access checks.
3. Open the form to inspect submissions, review individual responses and view results. Export CSV when permitted. Close submissions when collection ends.

A "File upload" question lets people attach a PDF, image or Word file (up to 5 MB) on the public form; staff open it from the submission, and the CSV export shows the file name.

**Limits:** only drafts can be edited or deleted. Published forms cannot be freely rewritten; prepare a new form when the questions need changing. A form labelled as an HR request does not itself perform the HRMS leave approval workflow. Poll response controls are not an identity-verification guarantee.

_Source: `app/Modules/Forms/Routes/web.php`; `Http/Controllers/Web/FormsWebController.php`; `Views/{create,show}.blade.php`._

## 12. Reports: preview and export allowed source data

1. Open Reports, create a report and choose an available source, columns and optional date range.
2. Save and open it to preview the result. Export CSV or PDF using the detail-page controls.
3. Keep sensitive definitions private. A private report is limited to its author or report managers; shared visibility does not remove source-data permission checks.

**Limits:** the registered sources are incidents, CRM inquiries, facilities work orders, store orders and real-estate listings. This is not an arbitrary SQL builder, an all-module join tool or a scheduled report-delivery service. Source permissions are required in addition to report permissions. Check column units: some monetary fields are stored/exported in minor units.

_Source: `app/Modules/Reports/Routes/web.php`; `Http/Controllers/Web/ReportsWebController.php`; `Services/{ReportDataSourceRegistry,ReportGeneratorService}.php`; `Views/{create,show}.blade.php`._

## 13. Workflow Automation: respond to implemented events

1. Open Workflow Automation and create a rule with a name and one of the offered events. The source module must be enabled and must actually perform that event.
2. Optionally add a condition using a field present in that event's payload. The web form offers equals, not equals, greater than, less than and text contains.
3. Choose **Dispatch Topbar In-App Notification** or **Log Institutional Audit Alert**. For a notification, enter an exact role name held by intended users in this organisation; the default `Super Admin` may match nobody. Templates can use `{rule_name}`, `{event}` and scalar event-payload fields.
4. Inspect the rule's execution logs and recipient count. Toggle the rule off when it should stop running.

**Offered events with real dispatch points:** incident logged (`incident.logged`); HR leave submitted (`leave.submitted`); CRM inquiry created (`crm.inquiry.created`); CRM lead converted (`crm.lead.converted`); store order placed and paid (`store.order.placed`, `store.order.paid`); facilities request created (`facilities.request.created`); memo dispatched (`memo.dispatched`); controlled document published (`document.published`); form submitted (`form.submitted`).

**Limits:** the web builder does not automate approvals, assign tasks, send arbitrary external webhooks or transfer money. Audit alerts write to the application log; they are not a new task or approval. Delivery uses queued event handling. **Test Run is a real execution, not a harmless preview:** it evaluates all active rules for the selected event in the organisation and can send actual notifications. Test only with deliberate payloads and recipients. A successful execution with zero recipients does not mean anyone was notified. Other events/actions present in engine code are not offered as customer web-builder workflows here.

_Source: `app/Modules/WorkflowAutomation/Routes/web.php`; `Http/Controllers/Web/WorkflowAutomationWebController.php`; `Services/WorkflowEngineService.php`; `Listeners/WorkflowDomainEventListener.php`; `Views/{create,show}.blade.php`. Dispatch points are in the corresponding source-module web controllers and `app/Modules/Store/Services/StoreInventoryService.php`._

## 14. Real Estate: parcels, listings and client allocations

1. Open Real Estate, create a project/enclave and register its parcels with the required boundaries and identifying details.
2. Maintain the parcel's compliance details and supporting documents. Advance through the available stages only when the required records have been supplied.
3. Create a public listing with its marketing details/images. Allocate an eligible parcel to a client and maintain its installment schedule.
4. Clients use Client Portal to review their allocations and initiate supported gateway payments. Authorised staff record offline receipts with a reference where offered. Open the receipt for a recorded paid installment.
5. Where Vendor Marketplace is configured, dispatch a related expert/material service job from the parcel controls.

**Limits:** recorded compliance stages and uploaded documents are not an independent legal title verification or a guarantee from a public authority. A payment initiation is not a receipt; wait for confirmed fulfillment. The client portal shows records associated with the signed-in client, not every allocation.

_Source: `app/Modules/RealEstate/Routes/{web,public}.php`; `Http/Controllers/Web/{RealEstateWebController,ClientPortalWebController,PublicRealEstateWebController}.php`; `Services/LandAcquisitionStateMachine.php`; `Views/index.blade.php`._

## 15. Vendor Marketplace: service jobs and escrow records

1. Open Vendor Marketplace. Authorised managers configure category rate cards and register service providers before dispatching a job.
2. Create the service job and issue its proforma invoice. Review the disclosed fee split before funding escrow through the configured gateway or the authorised offline-receipt process.
3. The awarded vendor records completion when the job and funding state allow it. Authorised staff review completion and release/settle escrow using the available controls.
4. Open a dispute when necessary; authorised staff record its resolution. Finance can record an external payout reference for a payout held for disbursement.

**Limits:** escrow release, fee allocation and payout status are application records. They do not guarantee an external bank transfer or automatic payout by the gateway. Finance must verify actual disbursement and retain the external reference. Do not treat a pending checkout as funded escrow or a dispute record as an automatic refund.

_Source: `app/Modules/VendorMarketplace/Routes/web.php`; `Http/Controllers/Web/VendorMarketplaceWebController.php`; `Services/EscrowSettlementService.php`; `Views/index.blade.php`._

## 16. Facilities Management: assets and maintenance requests

1. Register buildings and spaces, then add institutional assets with their location and lifecycle information.
2. Open an asset and create a preventive-maintenance schedule, or raise an institutional work order. Maintain schedules as equipment requirements change.
3. Assign and update work orders, then complete or cancel them using the permitted transitions. Automatic scheduled work-order generation requires the installation's background scheduler to be operational.
4. For occupant service requests, create the request with the appropriate building/space details. Vendor Marketplace handles the connected service-job and escrow workflow where configured.

**Limits:** completion can be blocked by assignment, service-job and funding state. Registering an asset or maintenance schedule does not itself procure parts or pay a contractor.

_Source: `app/Modules/FacilitiesManagement/Routes/web.php`; `Http/Controllers/Web/FacilitiesManagementWebController.php`; `Console/Commands/GeneratePreventiveWorkOrdersCommand.php`; `Views/index.blade.php`._

## 17. Store: products, orders and configured credit packages

1. Open Products to register products when you have management permission. Use the available store checkout controls to place an order.
2. Complete checkout through the configured payment gateway. Open Orders to inspect payment state. Authorised staff can confirm an offline payment with its required reference or cancel an eligible order.
3. Open Platform packages to purchase an available service-credit package. Credits are applied after verified payment fulfillment.

**Limits:** checkout creates a pending order/purchase; a redirect alone does not prove payment succeeded. Credit packages must be configured before they can be bought; an empty package list is not a free-credit entitlement. This guide does not promise shipping, returns management, recurring orders or a complete public storefront editor.

_Source: `app/Modules/Store/Routes/web.php`; `Http/Controllers/Web/StoreWebController.php`; `Services/StoreInventoryService.php`; store product, order and platform-package views._

## 18. Finance: invoices, payments and the ledger (paid add-on)

1. Open Finance, then Customers, and add the people or organisations you invoice. Add an email address if you want to send them a payment link.
2. Open Invoices and create an invoice (or a quote). Save it as a draft, check it, then choose Issue. Issuing numbers the invoice and posts it to the ledger.
3. Share the payment link or email the invoice. When the customer pays through Paystack the payment is recorded automatically; otherwise open Payments and record a bank, cash or mobile money payment and apply it to the invoice.
4. Mark suppliers in Contacts, then record what you owe under Bills (approve to post it, then pay it) and small purchases under Expenses. Under Banking, add your bank account, import its CSV statement and match each line to the books. Reports has profit and loss, balance sheet, cash flow, fund report, aged receivables and payables, and the trial balance; Recurring schedules repeat invoices.

5. Not sure about VAT yet? Under Settings choose "Switch on VAT" to plan as if you are registered: it adds the Ghana tax codes, lets you pick a tax on invoice, bill and expense lines, and fills Reports, VAT (output tax on sales less input tax on purchases, split by VAT, NHIL and GETFund). You can switch it off again.
6. Attach receipts and supplier documents to bills and expenses. Under Payouts, fetch Paystack payouts and record each one: the money moves from the Paystack clearing account to the bank and Paystack's fees are booked as a charge.
7. Every report downloads as CSV or PDF. Customer statements are on the Contacts list. At year end, Settings has a guided "Close a financial year" that moves profit to retained earnings and locks the books.

**Limits:** posted entries cannot be edited; correct them by voiding or reversing. Online payment needs the organisation's own Paystack keys. The VAT report prepares the figures for a return but does not file one. GRA e-VAT: you can switch on "prepare invoices for e-VAT", which marks each taxed invoice as waiting; there is no certified GRA connection yet, so nothing is submitted until one is set up. Foreign currency: choose USD, EUR, GBP, NGN or XOF on an invoice or quote and enter the exchange rate; the invoice stays in that currency while your books record it in your own currency at the rate. When the money arrives, record the payment with the rate it arrived at; the difference is booked as an exchange gain or loss. Foreign-currency invoices carry no tax, cannot be paid online, and a payment must settle them in full. Bills, expenses and bank accounts are in your own currency only. Stock: tick "Keep track of stock" on an item (with an opening quantity and a reorder level). Issuing an invoice takes the quantity out, a credit note puts it back, voiding undoes it, and the Stock page shows levels and what to reorder; goods received are recorded there too. Stock counts units only and does not post to the ledger. If you also use Project Management, Invoices shows "Bill project time": pick a project and period, enter an hourly rate, and a draft invoice is created with a line per task; those hours are marked billed until the invoice is voided.

_Source: `app/Modules/Finance/Routes/web.php`; `Http/Controllers/*Controller.php`; `Services/{LedgerService,InvoiceService,PaymentService}.php`; finance views._

## 19. Donations: donors, campaigns and receipts (paid add-on for foundations and NGOs)

1. Turn on Finance first, then open Accounting, Settings and choose "Add foundation / NGO accounts" so net assets, donation and grant income and programme costs exist. Create your funds there, marking any that donors restricted to a purpose.
2. Open Donations, then Donors, and add the people and organisations who give. Add an email address if you want to send receipts.
3. Open Campaigns and create an appeal with a goal. Link it to a fund and every gift to that campaign lands in that fund.
4. Open Donations and record each gift. It posts to the ledger at once: money into your bank, income against the fund. Gifts to restricted funds use a separate restricted income account.
5. Open Pledges to record promises to give, one-off or regular. When the money arrives, choose Receive instalment; it becomes a donation with a receipt and the next due date moves on.
6. Share your public giving page (the link on the Overview). Once Paystack keys are added under Accounting settings, visitors can give by card or mobile money and each confirmed gift is recorded and receipted automatically.
7. Open or email the receipt from the donations list. The Overview shows what you raised, your top donors and campaign progress; the Fund report under Accounting shows income and spending by fund.

On a pledge, "Payment link" makes a link you can send the donor; paying it books the instalment, receipts it and moves the due date on.

On a pledge, "Payment link" leads the donor to a page where they can tick a box to let future instalments be charged to the same card automatically. Each due day (7:00) the saved card is charged once; a failed charge is retried the next day, and after three failures the card is removed and you are alerted. Every automatic receipt carries a link for the donor to stop it, and staff can use "Stop auto-charge".

**Limits:** automatic charging needs the donor's consent and a reusable card, and there are no tax-relief claims yet. Online giving needs the organisation's own Paystack keys. Voiding a gift reverses its ledger entry and keeps the receipt number.

_Source: `app/Modules/Donations/Routes/web.php`; `Services/DonationService.php`; donations views._

## 20. Grants: funders, agreements and funder reporting (paid add-on for foundations and NGOs)

1. Turn on Finance first, then open Grants, then Funders, and add the organisations that fund you.
2. Open Grants and create a grant with its amount, dates and purpose. A restricted fund is created for it automatically, so its income and spending are reported on their own. Mark it Awarded when the agreement is signed.
3. Open the grant and plan its instalments. When money arrives, choose Receive: it posts to your bank and to grant income against the grant's fund.
4. Tag bills and expenses with the grant's fund so the grant page can show how much has been spent and what is left.
5. Add the reports the funder expects with their due dates, and mark each submitted. The Overview lists overdue instalments and reports.

**Limits:** spending counts expenses tagged to the grant's fund inside the grant's dates; on each grant you can set budget lines per expense account and see budget against spending, and download a funder report (CSV or PDF). There are no funder-specific report templates or multi-currency grants yet.

_Source: `app/Modules/Grants/Routes/web.php`; `Services/GrantService.php`; grants views._

## 21. Volunteers: sign-up, opportunities and hours (paid add-on)

1. Open Volunteers and add the people who help, or share the public sign-up link on the Overview. Public sign-ups appear as awaiting approval; open one and choose Approve.
2. Open Opportunities and create events or tasks, with a limited number of places if you need one. On a volunteer's page, sign them up for an opportunity.
3. Open Hours and log time a volunteer gave. Someone with approval rights then approves or rejects it. Only approved hours count in the totals.
4. The Overview shows active volunteers, hours this year, who is waiting for approval, and the most hours given.

Volunteers can sign in without a password at the link at the bottom of your public sign-up page (`/volunteer/<org>/portal`): they enter their email, get a one-time link, and can then see their hours, log new hours for approval, sign up for opportunities and download their certificate.

**Limits:** staff still approve hours before they count; the portal is for active volunteers only. On a volunteer's page, Certificate prints a certificate of service from approved hours; on Opportunities, Roster prints the sign-up list. There are no background-check records or shift scheduling yet.

_Source: `app/Modules/Volunteers/Routes/web.php`; `Services/VolunteerService.php`; volunteers views._

## 22. Memberships: types, members, dues and renewals (paid add-on)

1. Open Memberships, then Membership types, and create the kinds of membership you offer with a fee and how many months one payment lasts. A fee of 0 is a free or honorary type.
2. Add members on the Members page, or share the public join link from the Overview. A paid type raises the dues invoice in Finance straight away; a public applicant is sent to pay it online when your payment account is connected.
3. A member becomes active when the dues invoice is paid, and stays active until the end of the paid period. The member page shows the payment link, dues history and actions: invoice dues, activate without an invoice (honorary), cancel, reinstate.
4. Each morning the system applies paid dues, expires lapsed members and invoices renewals 30 days ahead for types set to auto-renew. You get an alert for each renewal invoice raised.

Members can sign in the same way at `/join/<org>/portal` to see their status, pay or renew their dues online, and check their dues history.

**Limits:** there are no membership cards, certificates, voting or family and group memberships yet. Dues are income account 4230 in Finance.

_Source: `app/Modules/Memberships/Routes/web.php`; `Services/MembershipService.php`; memberships views._

## 23. Results Framework (paid add-on)

1. Open Results Framework for the active indicator verdicts and programme progress. Open **Programmes** to create a programme and build its results chain from goal through outcomes, outputs and activities. Add assumptions and risks to the relevant result. If Grants is enabled, you can link an agreement on the programme form.
2. Open **Indicators** and choose the programme and result, unit, baseline, target and measurement dates. Add a definition and means of verification so reviewers can reproduce the figure.
3. Choose **Enter readings by hand** or select a measure from an enabled source module. Beneficiaries, Volunteers, Donations, Grants, Memberships and Forms supply live measures. Some measures have filters for programmes, services, campaigns or forms. A disabled source shows as unavailable.
4. On the indicator page, add manual readings and optional gender, age-band or location breakdowns. Each breakdown must add up to its reading. Beneficiary measures provide live demographic breakdowns. Viewers without Beneficiaries access see restricted small figures and entire affected breakdowns are hidden. Restricted figures are also protected in charts and exports.
5. Add period targets individually or generate calendar-month or calendar-quarter targets, then adjust individual figures. The trend chart shows recent manual readings or visible live period results alongside targets and elapsed time. For a Behind or Missed indicator, add a variance reason and corrective action, then resolve the note when addressed.
6. Open a programme's **View logframe** for the results matrix and its CSV or PDF. From **Indicators**, download the overall report as CSV or PDF, or open its print view. Grant viewers with Results Framework access also see linked programme results on the agreement and in the funder CSV.

Use Forms for surveys and Quality Monitoring for departmental workplans and approvals.

_Source files are under `app/Modules/ResultsFramework`._

## 24. Board & Governance: meetings, minutes, resolutions and actions (paid add-on)

1. Open Board & Governance, then Members, and add the people on the board or committees with their position and term. Terms ending in the next 90 days are flagged on the Overview.
2. Open Meetings and schedule a meeting with its body (Board, committee or AGM), date, venue, quorum and agenda.
3. At the meeting, record attendance (present, apologies, absent). The page shows whether the quorum was met. Choose "Mark as held" once someone is recorded as present.
4. Write the minutes (saved as a draft) and record resolutions, which get references such as R-2026-001. Someone with approval rights then approves the minutes; approved minutes are locked, so corrections are recorded as a resolution at the next meeting.
5. Open Actions to record what people agreed to do, with an owner and a due date. Overdue actions show in red on the Overview.
6. "Meeting pack (PDF)" prints the agenda, attendance, minutes, resolutions and actions together.

**Limits:** there are no board papers or voting records per member, no e-signatures, and no automatic reminders. For policies that need review cycles and staff acknowledgement, use Document Management.

_Source: `app/Modules/Governance/Routes/web.php`; `Services/GovernanceService.php`; governance views._

## 25. Beneficiaries: register, consent, cases and services (paid add-on)

1. Open Beneficiaries, then Register, and register each person. They get a reference such as BEN-00001.
2. Record their consent before anything else: what they agreed to and the date. Until then services and case work are locked.
3. Record services delivered (food, medical, education, cash and so on) and open cases for people who need follow-up. Notes can be marked confidential.
4. If someone withdraws consent, choose Withdraw consent: no new services or case work can be recorded. If someone asks to be forgotten, choose Erase personal details: their name, phone, birth date and notes are deleted for good and only anonymous counts remain.
5. Staff without the "confidential" permission see references and initials only. The Access log lists who opened or changed each record. The Overview shows counts by programme, gender and region, with no personal details.

**Limits:** you can attach photos and documents (only people who may see personal details can open them, and each opening is logged) and record referrals to other services with a follow-up date. Anonymising a person deletes their files. "Field entry" is a phone-friendly page for recording services in the field: with no signal, entries are kept on the phone (only the beneficiary reference, never names) and are sent when it is back online, where consent and dates are checked again. Open it once with a signal so the page is saved for offline use. The access log records views and changes inside the application, not database-level access.

_Source: `app/Modules/Beneficiaries/Routes/web.php`; `Services/BeneficiaryService.php`; beneficiaries views._

## 26. Payroll: pay groups, runs and payslips (paid add-on)

1. Open Payroll, then Setup. Create a pay group for each way you pay people (monthly salary, hourly, per visit), the pay items (earnings, deductions, employer contributions) and each employee's pay profile with bank or mobile-money details.
2. Start a run for a pay period. Calculate it, check the register and the warnings (missing rates, unapproved timesheets), then send it for review.
3. A different person approves the run. Once locked it is never edited: a correction is made in a separate adjustment run.
4. Download the payment file for your bank, post the journal to Finance, and mark the run paid. Employees open My payslips to see their own payslip and can download it as a PDF.
5. When a run is marked paid, each employee with an email address is emailed that their payslip is ready (a sign-in link, no amounts). Turn this off in Setup, "Payslip emails", or use "Send payslip emails" on a paid run to send any that are still waiting.
6. If an outside payroll provider calculates tax for you, choose the "Export only" rule pack and use "Download for an outside payroll provider": one row per person with regular and overtime hours, each earning, and gross pay.

**Ghana:** choose the "Ghana (PAYE and SSNIT)" rule pack on a pay group to have PAYE and SSNIT calculated for resident employees from the Ghana Revenue Authority table effective 1 September 2026. It works one calendar month at a time and refuses months before September 2026. It does not apply the overtime or bonus concessions, non-resident or casual rates, or the SSNIT minimum, so those are taxed as ordinary pay. The rates were taken from the GRA's website on 2 December 2026, and the employer 13% and the Tier 1 and Tier 2 split from payroll guides, so have your accountant confirm them before you rely on the figures.

**Any other country:** choose the "Custom tax and contribution tables" rule pack and enter your own rules in Setup, "Tax and contribution tables": an income tax table (bands of pay and a rate each, measured over a month, two weeks or a week, with a start date) and contribution rules (employee or employer, a rate of basic, gross, taxable or pensionable pay, an optional ceiling, and whether the employee's share is taken before tax). Each entry applies to pay periods starting on or after its date, so a change in the law is a new entry and old payslips are never rewritten. If you have tax tables but none covers a pay period, the run is refused rather than left untaxed. "Start from the Ghana figures" loads Ghana's table as entries you can edit.

**United States:** federal, state and local withholding, filings and year-end forms are not calculated here. Keep US pay groups on "Export only" and give the provider file to your payroll provider.

**Limits:** the custom tables apply to every pay group using that pack in the organisation, so use one country's rules per organisation. Items you define yourself (percent or fixed) still work alongside any pack. There is no payslip email or PDF yet. Run a month in parallel with your current process before relying on it.

_Source: `app/Modules/Payroll/Routes/web.php`; `Services/PayrollRunService.php`; payroll views._

## 27. Home Care: clients, care plans and the schedule (paid add-on)

1. Open Home Care, then Clients, and add each client with their address, directions and care needs. Each client is also a Beneficiaries record, so record their consent there before sharing their details. Door and gate codes are stored encrypted and need the sensitive permission.
2. Add contacts, then start an assessment and a care plan. Finalised assessments are kept, and a change is a new version. A plan needs tasks, a start date and a review date to be approved, and you are alerted before reviews fall due.
3. Open Schedule setup. Choose your timezone, add visit types and skills, add employees as caregivers, and give each their weekly availability and any date exceptions.
4. On a client's page add a recurring visit (days, time, length) and, if you wish, a usual caregiver. Visits are created for the coming weeks automatically each night. Add one-off visits there too.
5. Open Schedule to see the week by caregiver or by client, and Open visits for anything starting soon with nobody assigned. Open a visit to see who can go and why: an expired required credential, approved leave, a clash or a client's "do not send" list blocks a caregiver; availability, overtime and preferences only warn, and you can assign anyway with a written reason.

6. **Caregivers on their phones:** link each caregiver's user account to their employee record in HR, then use Schedule setup, "Give app access". They open My visits on their phone: today's visits, Check in, tick the care tasks, Check out, add a note, report an incident, or say they were unable to complete the visit. With no signal, what they record is kept on the phone and sent when they are back online. Door and gate details show only while online, from two hours before the visit, and are never saved on the phone.
7. **Reviewing visits:** a visit that started on time, ran as long as booked, had every task done and no incident is approved automatically. Anything else (late, much shorter or longer, tasks missed, incident, not delivered, no check-out) appears under Visit review for a coordinator to approve, adjust the minutes of, reject, or record by hand. You cannot review a visit you delivered, so give the review permission to more than one person. Late, missed and unclosed visits and incidents alert the office once; choose who is told under Alert Settings. In Schedule setup, "Visit rules" sets the lateness, length and location rules. In Payroll, a pay group paid by "Approved Home Care visit hours" pays the approved minutes at each person's hourly rate.

8. **Billing:** in Home Care, Billing then Rates, add what you charge for each visit type (per hour or per visit, optionally for one client only). On each client's page choose who is billed (a Finance contact, with an optional authorisation reference). Then open Billing, choose the period and Create draft invoices: one draft per payer appears in Finance, ready to review and send. Visits without a billing contact or a rate are listed with the reason, and visits still under review are left out. A visit can be billed once; voiding the invoice in Finance frees it again.
9. **Family portal:** a contact marked "may receive updates" with an email address, for a client whose consent is recorded, can sign in at `/family/your-organisation` with an emailed link (no password). They see the next two weeks of planned visits and the last month, who is coming (first name), whether each visit was completed and when, and the care tasks done. They never see notes, incidents, locations, phone numbers or door codes. If they are also the client's billing contact (same email), they see sent and paid invoices and can pay online. Every sign-in and page view is logged against the client. Removing the contact or withdrawing consent stops access immediately.

**Limits:** there are no visit notes for families, no caregiver pay rate per service, one billing contact per client, and no electronic visit verification submission to a state. Travel time is not calculated and a caregiver must already have a user account linked to their HR record. Location, when switched on, is read only at check-in and check-out and is cleared after the retention period you set.

_Source: `app/Modules/HomeCare/Routes/web.php`; `Services/SchedulingService.php`; home care views._

## 28. Point of Sale: tills, shifts and sales (paid add-on)

1. **Enable:** Point of Sale needs Finance. Enable Finance first, then Point of Sale. An administrator can run `php artisan pos:grant-permissions your-organisation` to give the admin roles every Point of Sale permission and create a Cashier role (view, sell, own shift).
2. **Setup:** the first visit to Point of Sale opens the setup page. Choose the kind of business (Shop, Supermarket, Pharmacy, Restaurant or Service counter) and whether shelf prices include tax. The kind sets sensible features (barcodes, weighed items, prescription notes and so on); change them any time under Settings. Under Settings also set your own approval PIN if you approve voids, refunds and large discounts, the receipt text and paper width (58 or 80 mm), which Finance account each payment method posts to, and the cash difference that alerts managers.
3. **Tills and items:** add your tills under Tills (two are included; each receipt number starts with the till's prefix). Under Items, add what you sell: each item is a Finance item, with a shelf price, a category, a barcode and an optional quick key. Stock-tracked items reduce stock on each sale.
4. **Open a shift:** a cashier opens Sell, picks the till and enters the opening float. Only one shift can be open on a till.
5. **Sell:** search, scan or tap a quick key, adjust quantities and discounts, then take payment: cash (with change), card or manual mobile money with a reference, a Paystack mobile money prompt to the customer's phone, or a split. Baskets can be held and resumed. Receipts print, or go by email or SMS with a link to a web copy. Voids within the same shift and returns afterwards are under Sales; anything beyond a cashier's own limits needs a manager's PIN.
6. **Close and approve:** at the end of the day the cashier records drops and pay-outs, counts the cash and closes the shift. A manager approves it under Shifts. Approval posts one journal to Finance for the shift (takings by payment method, sales by income account, tax, and any over or short), which you find under Finance, Journals, with the till and date in its memo.
7. **Reports and alerts:** Reports shows sales by day, item, category, cashier, till or payment method for any period, with CSV export, and items that have not sold. Managers are alerted to a large over or short, a shift left open for more than 16 hours, and a mobile money prompt still pending after 10 minutes; choose who is told under Alert Settings.

**Limits:** no offline selling (the sell screen needs a connection), no restaurant tables or kitchen tickets, no barcode label printing and no customer display yet. Cost of sales is not posted until inventory costing exists. Mobile money prompts need your Paystack account connected in Finance settings.

_Source: `app/Modules/PointOfSale/Routes/web.php`; `Services/SaleService.php`, `ShiftService.php`, `PosLedger.php`; point of sale views._

## When something does not work

- **403 / forbidden:** confirm you are signed in to the correct organisation. Ask an administrator to check the action permission, role assignment, employee/account link and department, ownership or participant restrictions. Report the module and action that failed. A hidden approval button may reflect permissions or lifecycle state.
- **404 / not found:** reopen the record from its current module list. Confirm the correct workspace and that the module is enabled; the record may have been removed, unpublished or intentionally hidden from your account. Public pages also depend on published state, audience and domain routing. Do not change identifiers to look for another organisation's records.
- **No navigation entry / empty list:** confirm enablement and role permissions, then clear search/status/date filters. Your audience or record relationship may legitimately show fewer entries than an administrator sees.
- **Validation error / blocked transition:** read the field errors, supply required information and check the record's current state. Draft-only editing, prerequisite reviews, required references and escrow funding can prevent an action.
- **Payment pending / missing notification:** avoid repeating payments to force a status change. Provide support with the order/proforma reference and time; ask them to inspect payment fulfillment or background delivery. Never send passwords, gateway secrets or full card details.
- **500 / server error:** report the screen, action, approximate time and a non-sensitive record reference to support. This is not normally fixed by granting yourself more permissions.

## Source verification and release limits (for administrators and support)

Source paths in module sections are relative to the named module directory unless prefixed with `app/`, `routes/` or `conductor/`. They are evidence pointers for maintainers, not addresses to paste into the browser. Use installed navigation and generated record links for customer access.

This guide was checked against routes, controller actions, representative views, module manifests and the report/workflow service implementations. It was not a live browser acceptance test, payment test or production verification. Existing uncommitted implementation work was present during review; deployment parity has not been established.

Operator checklist before customer rollout: verify intranet with a published controlled document; incident task/report screens with real assignments; memo detail with To/CC/BCC recipients; document detail in a dedicated tenant database; newly created organisation administrators' module permissions; HRMS enablement and cross-tenant setup; invoice/newsletter routes. Release approval remains pending acceptance of these checks on the installed version.

In-app access is available through the authenticated `help.modules` route, the workspace Help menu and shared module-home help prompts. The guide is bundled from `docs/MODULE_QUICKSTARTS.md`; a missing bundle shows a support message instead of the guide. Module bundles, usage billing configuration, tax configuration and the separate pricing sheet are outside this quickstart. No pricing or tax figures are asserted here. Backup configuration and restore verification are operational work outside this guide.
