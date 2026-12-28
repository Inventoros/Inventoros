You can use one account to work in several organizations. Your **home organization** owns your account. Each organization you join can give you a different base role, custom roles and warehouse assignments. The **active organization** is the one you are working in now.

## Switch organizations

Open the organization switcher in the top bar and select a name to go to that organization's dashboard. Switching applies to every tab in the same browser session and clears the selected warehouse. Refresh an older tab before submitting a form there.

Choose **All organizations** to search the organizations you can work in. Each row shows your role and lets you switch or open **Members** or **Settings** where you have permission. Figures load after the list and depend on your permissions in each organization. For example, someone who can view orders sees open orders and orders created in the last 30 days. **Purchase receipts (30 days)** counts purchase stock adjustments, one per received line.

The overview is available if you belong to at least two active organizations or can create an organization. A pending invitation for your verified email also makes the switcher visible. If you have no active organization, the dashboard directs you to **No active organization**, where you can respond to a pending invitation or follow the instructions to request one.

## Create an organization

1. In the switcher or the overview, choose **New organization**.
2. Enter the name and choose the currency and time zone. **Create a first warehouse** is preselected. Give it a name to create it as the default warehouse, or clear the box to add one later.
3. Choose **Create organization**. Inventoros switches you into the new organization as an administrator and opens **Members**. Your account still belongs to your original home organization.

The installation operator controls who sees **New organization** with `INVENTOROS_ORGANIZATION_CREATION`. Creation requires a signed-in user with the base `admin` role and `manage_organization` in the active organization.

| Setting | Who can create from the web app |
| --- | --- |
| `installation` (default) | An administrator working in the installation administrator organization. This is the organization identified by `INVENTOROS_PLUGIN_ADMIN_ORG`, or the first organization when unset. |
| `administrators` | An administrator working in any organization. |
| `off` | Nobody. |

## Manage members

Open **Admin > Members** in the organization you want to staff. This requires `manage_members`. Search by name or email to see both home users and people added from elsewhere, along with their access here. **Admin > Users** lists the accounts this organization owns. Use it for a home user's account details and base role.

Choose **Add member**, then select how the person will join.

- **Someone you work with** searches for colleagues in other organizations where you also hold `manage_members`. Select a person, choose their access here and add them immediately.
- **Invite by email** takes the person's email, an optional name and the access to grant on acceptance. You see the same confirmation for a new address and an existing account outside this organization. Someone who already has an account signs in with the invited address and accepts to gain a membership. Someone new enters their name and sets a password when accepting. This organization becomes their home.

Invitations expire after seven days by default (`INVENTOROS_INVITATION_EXPIRES_DAYS`). Use **Members > Pending invitations** to resend or revoke one. Resending replaces the old link and starts a new expiry period. Recipients with a verified matching email can also accept or decline in the switcher. Those with an unverified address must open the emailed link.

Use **Edit access** to change an added member's base role or either kind of member's custom roles. Only administrators can grant the `admin` or `manager` base role. Delegated managers can grant only permissions they hold and cannot edit a more privileged member. Members cannot edit their own access here.

Warehouse assignments also apply per organization. Changing them requires `manage_warehouse_users` and is limited to warehouses you can access. If you can access only some warehouses, give each new member at least one of them, unless unassigned members see none. By default a member with no assignments can access every warehouse. Enable **Restrict users to their assigned warehouses** on the Warehouses page to limit unassigned members to none. Only administrators and holders of `access_all_warehouses` (with `manage_warehouse_users`) can change this setting. Administrators and holders of `access_all_warehouses` retain access to all warehouses there.

## Withdraw a member or leave

Choose **Withdraw** on an added member to remove their membership, role assignments, warehouse assignments and API tokens for this organization. Adding or withdrawing someone, or creating or deleting their account, also revokes any invitation still pending for them here. Directly adding or withdrawing a member sends them an email and, if they have a home organization, a notification there.

To leave an organization you joined, open **Account Settings > Organizations**, choose **Leave** beside its name and confirm your password if prompted. Leaving removes the same access as withdrawal. You cannot leave or be withdrawn from your home organization. Before the last administrator can leave, be withdrawn or be demoted on Members, another member must hold the base administrator role.

## REST API

Membership writes are available over REST in the token's organization. Both the user and token need `manage_members`. Your installation lists the request fields in its API reference at `/docs/api`.

| Path | Operations |
| --- | --- |
| `/api/v1/organization/members` | `GET` lists members. `POST` adds an eligible colleague. |
| `/api/v1/organization/members/{user}` | `PATCH` updates access. `DELETE` withdraws an added member. |
| `/api/v1/organization/invitations` | `GET` lists pending invitations. `POST` sends one. |
| `/api/v1/organization/invitations/{invitation}` | `DELETE` revokes a pending invitation. |

Organization creation takes place in the web app. GraphQL offers read-only user queries. MCP's read-only `who_am_i` lists the user's active organizations and marks the home organization when present.
