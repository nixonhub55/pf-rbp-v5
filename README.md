# Payfactor RBP React

From this directory, install dependencies with `npm ci`. Set the database connection in `.env` using `.env.example` as a reference, or provide the same variables to PHP through its environment. The API uses PHP 8.2 with PDO MySQL, OpenSSL, and mbstring.

Run `npm run api` and `npm run dev` in separate terminals. Open the URL printed by Vite. With `RBP_MODE=0` (the default), RBP reads the kiosk's `current_user` and `database` cookies as launch context. With `RBP_MODE=1`, sign in through React with a Payfactor account assigned an RBP role. The mode selector changes the data source for the signed-in session.

- Standalone mode manages records using the existing RBP master procedures and their reference lists.
- Existing Payfactor mode uses Payfactor position mappings and the RBP salary band catalog shared with Standalone.

The supplied Employment Types, Work Mode, and Locations routines omit status on writes, and the Locations routine assigns the city to the time zone on updates. The API uses parameterized statements for those write paths to persist the form values.

## Deploy to Apache

Run `npm run build` and copy the contents of `dist/` to the live deployment directory. It contains `index.html`, `assets/`, and the PHP `api/`. Keep a separate `.env` outside the served directory, using `.env.example` as a reference for the database settings and `RBP_MODE`.

In the Apache virtual host for `pfnew.payfactor.ft:8083`, add the following directives. Substitute the actual deployment and configuration paths, and ensure PHP is enabled for the deployment directory.

```apache
Alias "/pf-rbp-v5/" "C:/Apache24/deploy/pf-rbp-v5/"
<Directory "C:/Apache24/deploy/pf-rbp-v5/">
    Options -Indexes
    DirectoryIndex index.html
    Require all granted
    SetEnv RBP_ENV_FILE "C:/Apache24/config/pf-rbp-v5.env"
</Directory>
```

Reload Apache and open `http://pfnew.payfactor.ft:8083/rbp-v5/`. The browser resolves `./api/` from the app URL. Change the hostname, port, or mount path in Apache and use the new URL with a trailing slash. You can reuse the same build at the new URL.

### Existing Payfactor kiosk handoff

Deploy the kiosk launcher and RBP on the same hostname. Set `RBP_KIOSK_SECRET` to the same randomly generated secret in both server configurations. Use at least 32 random bytes and keep the value private. In RBP, set `RBP_MODE=0` and `RBP_KIOSK_DATABASES` to the comma-separated database names this deployment serves. The configured MySQL account needs access to those databases. Publish both apps over HTTPS.

Click **Recruitment Business Process** from the signed-in kiosk. RBP verifies the short-lived handoff, resolves the recruitment role against the signed database, and opens the dashboard. The launcher cookies can still display context when there is no verified session.

For Payfactor Admin, install `deployment/admin-launch-rbp.php` as `/api/rbp-launch/index.php`, configure the same `RBP_KIOSK_SECRET` on that endpoint, and set the Admin **Recruitment Business Process** link to `/api/rbp-launch/`. The endpoint uses the authenticated Admin session to sign the handoff. Keep that link in the Admin source so it survives future Admin builds.

### Recruitment workflow

Sign in with an existing Payfactor account assigned the Staff or Manager recruitment role. Both modes use the following workflow. System Admin uses **Settings → Identity & Access** in Standalone to manage recruitment role assignments.

1. Open **Job Requisition → Requisition → Add Requisition**. Choose a configured position, check the approval route, and submit. The assigned approver responds in **For Approval**.
2. Use **Job Posting & Sourcing → Pending** to review the approved requisition and save a draft. Use **Draft** to mark it posted. Channel distribution and candidate intake continue through the existing channels.
3. Review incoming candidates in **Application Collection**. Complete the screening decision, schedule the interview, enter scores in **My Interviews**, and record the outcome under **Interview Outcome & Stage Transition**.
4. Prepare and route the offer under **Final Selection & Offer**. Record the candidate's response under **Log & Outcome** and hand over accepted offers under **Pre-Onboarding**.
5. Review the checklist in **Handover to Onboarding**, record orientation and the start date, then open **Employee Profile Sync (Payfactor)** to complete the profile and run the existing Payfactor sync procedure.

These workflow actions use the existing Laravel stored procedures and role assignments. Before deploying Existing Payfactor salary band mapping, apply [create-payfactor-position-salary-bands.sql](database/create-payfactor-position-salary-bands.sql) to the configured recruitment database.

The PHP API has a folder for each endpoint under `public/api/`: `session/`, `login/`, `logout/`, `mode/`, `dashboard/`, `settings/`, and `workspace/`. Standalone workflow endpoints are `requisition/`, `job-posting/`, `candidate-workflow/`, `offer/`, `onboarding-handover/`, `onboarding-orientation/`, and `employee-profile-sync/`. The root `api/index.php?action=…` URL also works for existing callers. All entry points share the same session and authorization checks.

Existing Payfactor mode hides Standalone reference maintenance for Employment Types, Work Mode, Locations, Cost Centers, Departments & Cost Centers, Job Position Track & Levels, Job Titles, and Band Reference. In **Add Requisition**, the position must have a department, cost center, and level on the same `vw_rbp_pf_position_mapping` row. The view supplies the position name, department, cost center, and level. Under **Settings → Salary Bands**, Staff map positions in their department to active bands from the Standalone catalog. A requisition requires a mapped band and uses its current minimum, midpoint, and maximum. Employment type, work mode, hiring assignments, and approvals remain requisition choices. On submit, the app derives the internal position and cost-center keys required by the shared recruitment procedures from the selected mapping. Interview templates and onboarding checklists are configured separately. Standalone uses the RBP title, location, and salary band.

## Employee setup and access

In Standalone mode, System Admins can open **Settings → Employee Setup** to add or upload reference records. Each tab provides a `code,name` CSV template. The tabs write directly to `labor`, `workmodeMaster`, `location`, `costCenter`, `department`, and `jobcategory`.

1. In **Settings → Identity & Access**, add an identity or upload `identityId,firstName,lastName,email` into `identity`.
2. Select **Configure** for the identity and save an Employee Movement using existing department, position, employment type, job category, cost center, and location codes. The movement is recorded in `employeeMovement`; the location is recorded on `identity`.
3. In **User Access**, select an active recruitment role from `rbpRoleMaster`. If the employee already has a Payfactor account, the workflow assigns the recruitment role without resetting it. For a new account, it saves the account in `users` and shows the generated initial password once for the administrator to copy. Role assignments use `rbpUserRoles`, the existing Payfactor recruitment lookup.

Both modes sign in through the existing Payfactor `users` table.

## Standalone position mapping uploads

Open **Job Position Track & Levels** or **Job Titles**, then choose **Upload mappings**. Each page provides its CSV template and a reference-code file. Add track and level mappings first so their levels can be used by the corresponding department in job title uploads.

- **Job Position Track & Levels** uses `positionCode,departmentCode,track,levelCode`. Use one row per level and the same department and track for each occurrence of a position.
- **Job Titles** uses `jobTitleCode,title,departmentCode,levelCode,employmentTypeCode,costCenterId,salaryBandCode`. Pick an active cost center ID for the department and a level mapped to that department.

Uploads add mappings in a single database transaction. Identical active mappings are skipped. Invalid or conflicting records reject the file and report the CSV record number. Use the existing detail forms to change a mapping already in use.
