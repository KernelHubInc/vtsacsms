# Module and function access for custom roles

## Give staff access

In **Admin** or **Operator**, open **People and access → Users & access**. Choose **Manage access** on a user, then choose the tenant, operator, or site where the role should apply. The role picker shows the presets and custom roles you can grant there. Review the resulting permissions at that scope and select **Add access**. For new staff, **Invite user** uses the same scope and role picker. To remove an existing grant, select **Remove role access**, pick the named role and location, and enter a reason.

Both environments use this flow. **Assign role** remains available above the list for selecting an existing membership. Repeating the same active grant does not create a duplicate. The operator portal never offers tenant-wide coverage or platform-panel roles. Scope and role selections are revalidated when submitted; a stale or altered selection shows a field validation message and creates no invitation or access.

| Predefined role | Scope | Day-to-day access |
| --- | --- | --- |
| Platform Administrator | Tenant | Onboard operators and manage workforce access. |
| Operator Administrator | One operator | Manage its staff and sites, and view scoped revenue. |
| Operator Access Administrator | One operator | Manage staff and station setup without finance, billing review, tariff publishing or charger-command authority. |
| Station Manager | One operator or site | Manage station details and hours, monitor charging sessions, and dispatch maintenance. |
| Station Viewer | One operator or site | Monitor charging stations and sessions. Payment totals require a separate finance grant at the site. |
| Finance Viewer | Tenant, operator, or site | View revenue and permitted payment, billing, and settlement records. |

Refunds, tariff publishing, remote commands, payout approvals, and report exports require separate grants. A user can have several roles, and their active grants combine. Use **Identity and audit → Roles → Create → Start from a predefined role** to copy an authorized preset into a custom role. `security:sync-permissions` synchronizes the six presets on staging and production. It does not assign roles or expand existing user grants. Existing legacy and custom roles retain their permissions.

The legacy **Operator administrator** role includes billing and charging-session review. A Production administrator without those permissions cannot delegate it. Choose **Operator Access Administrator** for staff and station administration, or ask a separately authorized Super administrator to grant a more privileged role. Do not add finance or review authority merely to dismiss a form error. **Onboard operator** remains immediately below Dashboard for authorized Production administrators; its organization, invitation and assignment permission checks remain in force.

## Configure a role

1. Sign in to `/admin` with platform-panel access, `identity.roles.view` and tenant-wide `identity.roles.manage`. You must already hold every permission you intend to include.
2. Open **Identity and audit → Roles**. Create a custom role or edit an existing custom role. System roles are protected.
3. Set a readable name and a tenant-unique key. Expand **Portal access** and select the operator or administration panel if this role should permit panel entry. A separate assigned role may also supply panel entry.
4. Expand each required module and select its individual functions. Opening a section grants no access. Select **View** where available to open that module's lists and navigation; action grants may need additional view permissions to use their portal screens. Functions reflect the permissions actually enforced by the application; some modules currently have one broad **Manage** function rather than separate create, update and delete grants.
5. Use **Remove module** to clear that module's functions. Refunds, remote commands, approvals, publishing and exports are individually selected; no module-wide enable action automatically grants them.
6. Before saving an edit, review the assigned membership/assignment counts beneath the page title. The edit applies to everyone assigned that role, including expired assignments if later renewed. Retain a separate administrator grant if you need continued role-management access.
7. Save. The audit trail records the previous and resulting permission lists. A role with zero grants is valid and supplies no access.

Unavailable checkboxes represent permissions the signed-in administrator cannot grant. Ask a Super administrator with the required authority to make those changes. A stale form or altered request that selects an unavailable function shows a validation message beside the function list and leaves the role unchanged. `RoleManager` independently enforces the grantor's authority; the form does not expand anyone's access. If permissions are revoked while the page is open, reload before continuing.

## Assign the role

Open **Users & access → Assign role**. Select the membership, operator or site coverage, and an available role. Tenant-wide coverage is offered only in Admin to authorized platform administrators. The grantor must hold assignment authority and all role permissions at that scope. Existing assignments need no replacement after a role edit.

Users can have multiple roles. Grants combine: removing Inventory from one role does not hide Inventory while another active assignment still grants it. Review every assigned role when removing access. Panel entry and the business modules are independent grants.

## Verify the result

With a representative affected user, reload the panel. Modules without authorized navigation entries disappear, including empty navigation groups. Try a bookmarked URL for a removed module: the server must deny it. Check view, mutation and export access separately, and verify a site-scoped user cannot see another site's records.

The landing dashboard remains available to panel users and shows its existing no-access state when reporting permissions are absent. Permission groups can include capabilities reserved for future workflows; selecting them does not create an unimplemented screen. Removing grants blocks subsequent authorized requests; it does not erase already downloaded files or screen content.

## Deployment and recovery

This change uses the existing `roles`, `role_permissions` and `role_assignments` tables. No migration is required. After deploying the application, run `security:sync-permissions` to materialize the predefined roles before testing the new Operator Access Administrator choice. Verify existing legacy/custom role permission lists and existing assignments are unchanged. Deploy through the normal application release procedure; do not edit production role tables directly. No mobile release is required.

To undo a role change, an authorized administrator restores the intended functions from the audit evidence and saves another audited change. Restoring application code does not undo permission changes already saved. Keep normal database backups and a separately authorized administrator account available.

Regression coverage: `RoleModulePermissionsTest` verifies explicit grants, removal from both panels, direct URL denial, additive roles, non-escalation, system-role protection, tenant isolation and catalog completeness.
