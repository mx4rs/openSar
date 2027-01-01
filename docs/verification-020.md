# 0.2.0 verification

Workspace forms → REST → transactions → tables below → SQLite snapshots. All columns are sensitive.

- role_bindings — id, user_id, role_code, scope_type, scope_id
- applications — id, region_id, status, missing_name, applicant_name, applicant_phone, circumstances, assigned_to_id, next_action, next_action_due_at, urgency, work_revision, created_by, created_at
- application_history — id, application_id, status, previous_status, comment, actor_id, created_at
- audit — id, actor_id, action, entity_id, created_at
- application_details — application_id, missing_age, last_seen_at, last_known_location, applicant_details, missing_details, circumstance_details, services_details, revision
- calls — id, application_id, outcome, note, contact, follow_up_at, actor_id, created_at, revision
- call_versions — id, call_id, outcome, note, contact, follow_up_at, revision, actor_id, created_at
- regions — id, code, name
- searches — serial, id, application_id, number, region_id, status, created_by, created_at
- timeline — id, search_id, actor_id, event_type, message, created_at
- leads — id, search_id, reporter_name, reporter_contact, description, latitude, longitude, confidence, status, revision, created_by, created_at
- lead_actions — id, lead_id, action, note, actor_id, created_at
- orientations — id, search_id, status, latest_version, created_by, created_at
- orientation_versions — id, orientation_id, version, format, content, status, revision, created_by, created_at
- files — id, search_id, original_name, mime, access_level, byte_size, sha256, created_by, created_at
- volunteers — id, user_id, full_name, callsign, phone, active, created_at
- registrations — id, search_id, volunteer_id, status, transport, seats_available, notes, arrived_at
- groups — id, search_id, callsign, leader_registration_id, members_revision, status, created_at
- group_members — group_id, registration_id
- tasks — serial, id, search_id, title, instructions, status, assigned_group_id, result, created_at
- deployments — id, search_id, group_id, task_id, departed_at, expected_return_at, returned_at
- active_people — volunteer_id, group_id, deployment_id
- equipment — id, inventory_code, name, category, status, current_issue_id, created_at
- equipment_issues — id, equipment_id, search_id, group_id, issued_by, issued_at, returned_by, returned_at
- notifications — id, user_id, application_id, kind, message, dedupe_key, created_at, read_at
- user_access — user_id, suspended, revision, changed_at
- access_history — id, user_id, actor_id, suspended, reason, created_at
- access_lock — id, revision
- submission_keys — user_id, request_key, request_hash, application_id, created_at
- commands — user_id, request_key, request_hash, result_status, result_body, authorization_hint, created_at
- deployment_details — deployment_id, departed_by, returned_by, responsible_user_id, cancelled_at, departure_recorded_at, return_recorded_at
- deployment_people — deployment_id, volunteer_id, registration_id
- deployment_corrections — id, deployment_id, actor_id, reason, before_data, after_data, created_at
- deployment_alerts — id, user_id, deployment_id, due_at, alert_key, created_at, read_at

Report forms can persist payloads in sessionStorage. Report list filters use missing_name LIKE. Details JSON is decoded after access checks. Calls retain previous versions. Notifications, timeline, audit and command result_body are independent copies. Files are UUID objects outside the database. REST output, download clients, browser memory, reverse proxy logs, WP accounts and external backups need separate controls.

## Scope and role oracle

Global covers the installation. Region/search/task require a matching context supplied by the handler. Anonymous, suspended and unassigned accounts receive no template permissions. Restricted downloads also require sensitive read. Security Center requires manage_options and a global wildcard.

- system-administrator — '*'
- team-leader — 'applications.read', 'applications.manage', 'searches.read', 'searches.sensitive.read', 'searches.update', 'searches.archive', 'volunteers.manage', 'groups.manage', 'audit.read', 'roles.manage', 'users.manage', 'regions.manage', 'notifications.read'
- search-coordinator — 'applications.read', 'applications.manage', 'applications.convert', 'searches.read', 'searches.sensitive.read', 'searches.update', 'sectors.manage', 'volunteers.manage', 'groups.manage', 'groups.depart', 'groups.return', 'tasks.manage', 'tracks.upload', 'information.manage', 'files.manage', 'notifications.read'
- inforg — 'applications.read', 'searches.read', 'searches.sensitive.read', 'information.manage', 'tasks.manage', 'files.manage', 'notifications.read'
- hotline-operator — 'applications.create', 'applications.read', 'applications.manage', 'applications.contact.read', 'notifications.read'
- hq-registrar — 'searches.read', 'volunteers.manage', 'groups.manage', 'groups.depart', 'groups.return', 'notifications.read', 'equipment.manage'
- cartographer — 'searches.read', 'sectors.manage', 'tracks.upload', 'files.manage'
- group-leader — 'searches.read', 'groups.depart', 'groups.return', 'tasks.report', 'tracks.upload', 'files.manage'
- searcher — 'searches.read', 'tasks.report', 'tracks.upload'
- remote-helper — 'searches.read', 'information.manage', 'tasks.manage', 'files.manage'

## Route inventory

- class-sar-access.php `register_rest_route( 'sar-control/v1', '/users/(?P<id>\d+)/access', array(`
- class-sar-admin-ui.php `register_rest_route( 'sar-control/v1', '/settings', array(`
- class-sar-administration.php `register_rest_route( 'sar-control/v1', '/access-scopes', array(`
- class-sar-administration.php `register_rest_route( 'sar-control/v1', '/regions', array(`
- class-sar-administration.php `register_rest_route( 'sar-control/v1', '/role-bindings', array(`
- class-sar-administration.php `register_rest_route( 'sar-control/v1', '/role-bindings/(?P<id>\d+)', array(`
- class-sar-administration.php `register_rest_route( 'sar-control/v1', '/roles', array(`
- class-sar-administration.php `register_rest_route( 'sar-control/v1', '/users', array(`
- class-sar-applications.php `register_rest_route( 'sar-control/v1', '/applications', array(`
- class-sar-applications.php `register_rest_route( 'sar-control/v1', '/applications/(?P<id>[a-fA-F0-9-]+)/status', array(`
- class-sar-applications.php `register_rest_route( 'sar-control/v1', '/applications/(?P<id>[a-fA-F0-9-]+)/history', array(`
- class-sar-applications.php `register_rest_route( 'sar-control/v1', '/applications/(?P<id>[a-fA-F0-9-]+)/work', array(`
- class-sar-applications.php `register_rest_route( 'sar-control/v1', '/application-assignees', array(`
- class-sar-applications.php `register_rest_route( 'sar-control/v1', '/applications/draft-access', array(`
- class-sar-calls.php `register_rest_route( 'sar-control/v1', '/applications/(?P<id>[a-fA-F0-9-]+)/calls', array(`
- class-sar-calls.php `register_rest_route( 'sar-control/v1', '/applications/(?P<id>[a-fA-F0-9-]+)/calls/(?P<call_id>[a-fA-F0-9-]+)', array(`
- class-sar-control.php `register_rest_route(`
- class-sar-control.php `register_rest_route(`
- class-sar-details.php `register_rest_route( 'sar-control/v1', '/applications/(?P<id>[a-fA-F0-9-]+)', array(`
- class-sar-equipment.php `register_rest_route( 'sar-control/v1', '/equipment', array(`
- class-sar-equipment.php `register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/equipment/issues', array(`
- class-sar-equipment.php `register_rest_route( 'sar-control/v1', '/equipment/issues/(?P<id>[a-fA-F0-9-]+)/return', array(`
- class-sar-files.php `register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/attachments', array(`
- class-sar-files.php `register_rest_route( 'sar-control/v1', '/attachments/(?P<id>[a-fA-F0-9-]+)/(?P<action>file|preview)', array(`
- class-sar-information.php `register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/leads', array(`
- class-sar-information.php `register_rest_route( 'sar-control/v1', '/leads/(?P<id>[a-fA-F0-9-]+)/status', array(`
- class-sar-information.php `register_rest_route( 'sar-control/v1', '/leads/(?P<id>[a-fA-F0-9-]+)/actions', array(`
- class-sar-notifications.php `register_rest_route( 'sar-control/v1', '/notifications', array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'listing' ) ) );`
- class-sar-notifications.php `register_rest_route( 'sar-control/v1', '/notifications/(?P<id>[a-fA-F0-9-]+)/read', array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'mark_read' ) ) );`
- class-sar-operations.php `register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/tasks', array(`
- class-sar-operations.php `register_rest_route( 'sar-control/v1', '/tasks/mine', array(`
- class-sar-operations.php `register_rest_route( 'sar-control/v1', '/tasks/(?P<id>[a-fA-F0-9-]+)/draft-access', array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'draft_access' ) ) );`
- class-sar-operations.php `register_rest_route( 'sar-control/v1', '/tasks/(?P<id>[a-fA-F0-9-]+)/' . $path, array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, $callback ) ) );`
- class-sar-operations.php `register_rest_route( 'sar-control/v1', '/groups/(?P<id>[a-fA-F0-9-]+)/' . $path, array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, $callback ) ) );`
- class-sar-operations.php `register_rest_route( 'sar-control/v1', '/groups/(?P<id>[a-fA-F0-9-]+)/deployments', array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'group_history' ) ) );`
- class-sar-operations.php `register_rest_route( 'sar-control/v1', '/deployments/(?P<id>[a-fA-F0-9-]+)/correct-time', array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'correct_time' ) ) );`
- class-sar-operations.php `register_rest_route( 'sar-control/v1', '/deployments/(?P<id>[a-fA-F0-9-]+)/cancel', array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'cancel_mark' ) ) );`
- class-sar-operations.php `register_rest_route( 'sar-control/v1', '/groups/(?P<id>[a-fA-F0-9-]+)/responsibles', array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'responsibles' ) ) );`
- class-sar-orientations.php `register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/orientations', array(`
- class-sar-orientations.php `register_rest_route( 'sar-control/v1', '/orientations/(?P<id>[a-fA-F0-9-]+)/versions', array(`
- class-sar-orientations.php `register_rest_route( 'sar-control/v1', '/orientation-versions/(?P<id>[a-fA-F0-9-]+)/status', array(`
- class-sar-personnel.php `register_rest_route( 'sar-control/v1', '/volunteers', array(`
- class-sar-personnel.php `register_rest_route( 'sar-control/v1', '/volunteers/(?P<id>[a-fA-F0-9-]+)/account', array(`
- class-sar-personnel.php `register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/registrations', array(`
- class-sar-personnel.php `register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/volunteer-candidates', array(`
- class-sar-personnel.php `register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/groups', array(`
- class-sar-personnel.php `register_rest_route( 'sar-control/v1', '/groups/(?P<id>[a-fA-F0-9-]+)/members', array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'update_group_members' ) ) );`
- class-sar-searches.php `register_rest_route( 'sar-control/v1', '/applications/(?P<id>[a-fA-F0-9-]+)/convert-to-search', array(`
- class-sar-searches.php `register_rest_route( 'sar-control/v1', '/searches', array(`
- class-sar-searches.php `register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)', array(`
- class-sar-searches.php `register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/timeline', array(`
- class-sar-staff.php `register_rest_route( 'sar-control/v1', '/staff', array( 'methods' => 'GET', 'permission_callback' => array( 'SAR_Administration', 'manage_users' ), 'callback' => array( __CLASS__, 'listing' ) ) );`
- class-sar-staff.php `register_rest_route( 'sar-control/v1', '/staff/(?P<id>\d+)', array( 'methods' => 'GET', 'permission_callback' => array( __CLASS__, 'can_read' ), 'callback' => array( __CLASS__, 'card' ) ) );`
