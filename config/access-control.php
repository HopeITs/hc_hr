<?php

/*
 * The close guard of an editable dialog (GuardsModalClose, A5-M). requestClose()
 * only compares the entries with what the dialog opened with and either hides
 * it or raises the "Discard your changes?" question; discardChanges() hides it
 * and clears that dialog's own form. Neither reads a record or writes one, and
 * the dialog name they take is checked against the component's own list.
 */
$closeGuard = ['requestClose', 'discardChanges'];

return [
    'administrator_roles' => ['super-admin', 'HR-SYR'],

    /*
     * Which role a sign-in starts on, narrowest working role first (decided
     * 2026-11-24). 'HR-*' stands for every city HR role. HR-SYR and
     * super-admin come last on purpose: whoever holds them also holds a
     * narrower role and switches up only when the task needs it.
     */
    'login_role_order' => ['HR-*', 'manager', 'general-manager', 'employee', 'HR-SYR', 'super-admin'],

    /*
     * Raised roles stood down while their holder has no running contract, and
     * given back when one runs again; HR Syria is told (decided 2026-11-24,
     * App\Services\Access\OrgRoleSync). 'manager' is not listed: it follows
     * the org chart and is added or removed outright.
     */
    /*
     * How long a new account's temporary password can be used before HR has to
     * issue another (EmployeeActivation, decided 2026-12-02).
     */
    'temporary_password_days' => (int) env('TEMPORARY_PASSWORD_DAYS', 14),

    'suspend_without_contract' => ['super-admin', 'general-manager', 'HR-*'],

    /*
    |--------------------------------------------------------------------------
    | Permissions no role may ever hold
    |--------------------------------------------------------------------------
    |
    | These identify a specific person rather than a job, so a role carrying
    | one would hand that person's authority to everybody who holds the role.
    | They are created and displayed like any other permission and granted per
    | user from Access Management.
    |
    | Every bulk grant reads AccessPermissionCatalog::roleGrantableNames(),
    | which subtracts this list — the automatic grant for new administrator and
    | HR roles in App\Models\Role included. See config/recruitment.php for what
    | each one means.
    |
    */

    'never_granted_to_roles' => [
        // The chair and the secretary of the board are two people, not two jobs any role holds.
        'board-meetings.manage',
        'board-meetings.write-minutes',
        'recruitment-requests.submit-without-manager',
        // Whoever holds the mail provider's control panel confirms that people were added to the
        // groups there. Granted to that one person from Access Management, never to a role.
        'mail-lists.confirm',
        // Not person-identifying, but held back from every bulk grant for the
        // same reason: candidate export and erasure are answerable acts, so a
        // new HR role must not arrive able to do either. They are read with
        // User::hasExplicitPermission(), which also refuses the administrator
        // bypass — an administrator is granted them like anyone else.
        'recruitment-applicants.export',
        'recruitment-applicants.request-erasure',
        // Rewrites what "met" means on every applicant's screen, so a new HR
        // role must not arrive able to. Administrator roles pass without it;
        // anyone else is granted it per user from Access Management.
        'recruitment-indicators.manage',
    ],

    /*
     * Regional HR roles that cover more than their own city, by city slug.
     * A regional role not listed here covers exactly the city whose slug
     * follows "HR-" in its name.
     */
    'hr_role_cities' => [
        'HR-HMS' => ['HMS', 'RHO'],
    ],

    'system_roles' => [
        'super-admin',
        'general-manager',
        'HR-SYR',
        'HR-ALP',
        'HR-HMS',
        'HR-DMS',
        'HR-LAT',
        'HR-TAR',
        'manager',
        'employee',
    ],

    /*
     * Reference pages a role may not open, though its baseline still holds
     * the read permission (C0-Q4 answer 2, G-B-13 answer 2). The same list
     * takes them out of the menu and refuses their URL with 403, so the two
     * cannot drift. The permission stays: positions.view also opens the org
     * chart and the colleague drawer, which every role keeps.
     * Read through User::canOpenReferencePage().
     */
    'reference_pages_hidden_from' => [
        'centers' => ['employee'],
        'programs' => ['employee'],
        'positions' => ['employee', 'manager'],
        'project-basics' => ['employee', 'manager'],
    ],

    'role_baselines' => [
        'general-manager' => [
            'statistics.view', 'employees.view', 'employees.create', 'employees.update', 'employees.export',
            'contracts.view', 'contracts.create', 'contracts.update', 'contracts.export',
            'programs.view', 'programs.create', 'programs.update', 'centers.view',
            'positions.view', 'leaves.view-own', 'leaves.view-all', 'leaves.create',
            'leaves.update', 'leaves.decide', 'news.view', 'news.create', 'news.update',
            'checklists.view-own',
            'checklists.manage', 'project-basics.view', 'archives.view',
            'archives.create', 'archives.update', 'archives.delete', 'archives.share',
            'archives.download',
            'attendance.view-own', 'attendance.view',
            // Recruitment: the CEO holds this role, so he both raises requests
            // and approves his direct reports' requests.
            'recruitment-requests.view', 'recruitment-requests.manage',
            'recruitment-requests.submit', 'recruitment-requests.cancel',
            'recruitment-requests.approve', 'recruitment-requests.reject',
            'recruitment-requests.request-changes', 'recruitment-requests.export',
            'recruitment-vacancies.view', 'recruitment-campaigns.view',
            'recruitment-job-posts.view', 'recruitment-forms.view',
            'recruitment-links.view',
            // General managers can view and tag applicants for their campaigns.
            'recruitment-applicants.view', 'recruitment-applicants.tag',
            // Read-only, across every city like HR-SYR: see Badge::scopeVisibleTo().
            'badges.view',
        ],
        'manager' => [
            // Read-only, and only their direct reports' contracts (G-C-8):
            // see Contract::scopeVisibleTo().
            'contracts.view',
            'programs.view', 'centers.view', 'positions.view', 'leaves.view-own',
            'leaves.view-all', 'leaves.create', 'leaves.update', 'leaves.decide',
            'news.view', 'news.create', 'news.update',
            'checklists.view-own', 'project-basics.view', 'archives.view',
            'archives.create', 'archives.update', 'archives.delete', 'archives.share',
            'archives.download',
            // Their own timesheet and their direct reports' (Roster).
            'attendance.view-own', 'attendance.view',
            // Their direct reports' Permissions Library items (EntitlementAccess).
            'entitlements.assign',
            // Recruitment: the same role covers both sides of the first step —
            // a manager raises his own requests and approves his direct
            // reports'. Holding 'approve' is never sufficient on its own; the
            // workflow still checks that this user is the assigned approver for
            // that step.
            'recruitment-requests.view', 'recruitment-requests.manage',
            'recruitment-requests.submit', 'recruitment-requests.cancel',
            'recruitment-requests.approve', 'recruitment-requests.reject',
            'recruitment-requests.request-changes', 'recruitment-requests.export',
            // Managers can view and tag applicants for their campaigns.
            'recruitment-vacancies.view', 'recruitment-campaigns.view',
            'recruitment-applicants.view', 'recruitment-applicants.tag',
            // The pay of an offer already sent for a position he requested, and only that
            // (RecruitmentJobOfferPolicy::viewSalary). Never a draft, never another manager's.
            'recruitment-applicants.view-offer-salary',
        ],
        'employee' => [
            'programs.view', 'centers.view', 'positions.view', 'leaves.view-own',
            'leaves.create', 'leaves.update', 'archives.view',
            'archives.create', 'archives.update', 'archives.delete', 'archives.share',
            'archives.download', 'checklists.view-own', 'project-basics.view',
            'attendance.view-own',
        ],
    ],

    'groups' => [
        'access-management' => ['view', 'manage-employees', 'manage-roles', 'manage-permissions'],
        'statistics' => ['view'],
        'employees' => ['view', 'create', 'update', 'delete', 'export'],
        'contracts' => ['view', 'create', 'update', 'delete', 'export', 'amend'],
        'programs' => ['view', 'create', 'update', 'delete'],
        'centers' => ['view', 'create', 'update', 'delete', 'export'],
        'positions' => ['view', 'create', 'update', 'delete', 'export', 'mark-critical', 'view-replacements'],
        'leaves' => ['view-own', 'view-all', 'create', 'update', 'delete', 'decide', 'review', 'manage-balances', 'export'],
        'project-basics' => ['view', 'create', 'update', 'delete', 'export'],
        'news' => ['view', 'create', 'update', 'delete'],
        'badges' => ['view', 'create', 'update', 'delete'],
        'archives' => ['view', 'create', 'update', 'delete', 'share', 'download'],
        'checklists' => ['view-own', 'view-all', 'manage', 'deliver', 'receive'],
        'activity-log' => ['view'],
        'message-templates' => ['manage', 'use'],
        // 'confirm' is one named person's (never a role's): see never_granted_to_roles.
        'mail-lists' => ['manage', 'confirm'],
        // Attendance from the device report, scoped by the active role like the other pages: `view-own` is
        // every role's (an employee sees only their own timesheet); `view` lifts it to the people the role
        // looks after (a manager: direct reports; an HR role: its city; HR Syria, the general manager and
        // the administrators: everyone); `manage` (HR) uploads the report, links numbers and decides days.
        'attendance' => ['view-own', 'view', 'manage'],
        // The board's meetings. Members need none (a current board member on the employee record reads them);
        // `manage` is the chair's (schedule, move, cancel, decide absence requests), `write-minutes` the
        // secretary's (attendance, minutes, publishing). Person-level: see never_granted_to_roles.
        'board-meetings' => ['manage', 'write-minutes'],
        // Permissions Library (meeting 19/11, track 5): professional access tracked outside the system,
        // never a Spatie permission of its own. `manage-library` edits the items and their position
        // defaults (HR, administrators); `assign` adds, marks done and revokes a person's items (HR in
        // their city, a manager for direct reports only: EntitlementAccess).
        'entitlements' => ['manage-library', 'assign'],

        /*
         * Recruitment module. One of these is never attached to a role:
         * 'submit-without-manager' marks the handful of people at the top of
         * the org chart who have no manager to approve their own requests. It
         * is granted per user from Access Management — granting it to a role
         * would let anyone skip manager approval. See
         * config/recruitment.php:user_level_permissions.
         */
        'recruitment-requests' => [
            'view', 'manage', 'submit', 'cancel',
            'approve', 'reject', 'request-changes',
            'direct-open', 'export',
            'submit-without-manager',
        ],
        'recruitment-vacancies' => ['view', 'manage'],
        'recruitment-campaigns' => ['view', 'manage'],
        'recruitment-job-posts' => ['view', 'manage'],
        'recruitment-forms' => ['view', 'manage'],
        'recruitment-links' => ['view', 'manage'],
        // The rules behind the matching indicators shown on every application.
        'recruitment-indicators' => ['manage'],

        /*
         * Applicant records. Each sensitive act is its own permission rather
         * than riding on 'view': seeing a list must never imply reading a CV,
         * and writing a note must never imply moving an application. Tagging
         * one record, tagging many at once, and editing the tag list itself
         * are separate for the same reason. Accepting is a hiring decision
         * layered on top of change-status, and rejecting many at once (which
         * emails every one of them) is a grant of its own. 'manage' covers
         * campaign invites.
         */
        'recruitment-applicants' => [
            'view', 'manage', 'download-cv', 'add-notes', 'delete-notes', 'archive-cv', 'change-status',
            'tag', 'bulk-tag', 'manage-tags', 'accept', 'bulk-reject',
            // Phase 2 Task 7: create / edit / reschedule / cancel interviews
            // and record their outcome. Participants need no permission.
            'schedule-interviews',
            // Phase 2 Task 8: the aggregated view of every reviewer's
            // evaluation, and correcting / withdrawing someone else's.
            // Writing one's own evaluation needs none: it comes from being on
            // the interview.
            'view-evaluations', 'correct-evaluations',
            // Phase 2 Task 9: follow job offers / write them. Writing also
            // needs User::canViewSalary(), checked by the policy.
            'view-offers', 'manage-offers',
            // The pay figure of a sent offer, for the manager who requested
            // the position (RecruitmentJobOfferPolicy::viewSalary). The manager
            // role's baseline holds it; the policy keeps it to his own positions.
            'view-offer-salary',
            // Phase 2 Task 10: turn an accepted offer into an employee and a
            // contract. The policy also needs contracts.create and
            // canViewSalary(), and the employee side is checked against
            // EmployeePolicy.
            'convert-hires',
            // Phase 2 Task 11: take candidate data out of the system as a
            // file, and anonymize an applicant who asked to be forgotten.
            // Neither is attached to any role — see never_granted_to_roles.
            'export', 'request-erasure',
        ],
    ],

    /*
     * Server-side guards for mutation methods with an unambiguous action.
     * Components that use one save method for both create and update authorize
     * inside the component because the required permission depends on state.
     */
    'livewire' => [
        // Attendance: uploading, linking device numbers and deciding days. Each also checks the
        // permission and the city scope inside.
        // The device list. The component re-checks the permission and, for a city HR, the center's city.
        'attendance.devices' => [
            'register' => 'attendance.manage',
            'forgetSighting' => 'attendance.manage',
            'addBySerial' => 'attendance.manage',
            'edit' => 'attendance.manage',
            'saveDevice' => 'attendance.manage',
            'toggleBlock' => 'attendance.manage',
            'removeDevice' => 'attendance.manage',
            'createKey' => 'attendance.manage',
            'revokeKey' => 'attendance.manage',
        ],
        'attendance.upload' => [
            'updatedFile' => 'attendance.manage',
            'import' => 'attendance.manage',
            'linkNumber' => 'attendance.manage',
        ],
        // Each also checks who the person is and what the viewer may do with their month (MonthWorkflow).
        'attendance.timesheets' => [
            'openDay' => 'attendance.view',
            'saveDecision' => 'attendance.view',
            'clearDecision' => 'attendance.view',
            'openMonth' => 'attendance.view-own',
            'confirmMonth' => 'attendance.view-own',
            'approveMonth' => 'attendance.view',
            'approveAllReady' => 'attendance.view',
            'lockMonth' => 'attendance.manage',
            'lockAllApproved' => 'attendance.manage',
            'reopenMonth' => 'attendance.manage',
            'saveSigned' => 'attendance.manage',
            'removeSigned' => 'attendance.manage',
            // Answers the open day and moves to the next one; it goes through saveDecision.
            'answerDay' => 'attendance.view',
        ],
        // The board's meeting page: each action checks the chair / secretary permission inside too.
        'board.meetings.index' => [
            'openAdd' => 'board-meetings.manage',
            'saveMeeting' => 'board-meetings.manage',
            // "Yes, add it as an extra meeting": runs saveMeeting(), which checks BoardAccess::canManage.
            'confirmSameWeek' => 'board-meetings.manage',
        ],
        'board.meetings.show' => [
            'saveDetails' => 'board-meetings.manage',
            'cancelMeeting' => 'board-meetings.manage',
            'restoreMeeting' => 'board-meetings.manage',
            'decideAbsence' => 'board-meetings.manage',
            'setAttendance' => 'board-meetings.write-minutes',
            'saveSection' => 'board-meetings.write-minutes',
            'editSection' => 'board-meetings.write-minutes',
            'removeSection' => 'board-meetings.write-minutes',
            'saveFollowUp' => 'board-meetings.write-minutes',
            'editFollowUp' => 'board-meetings.write-minutes',
            'removeFollowUp' => 'board-meetings.write-minutes',
            'saveMinutesHeader' => 'board-meetings.write-minutes',
            'publish' => 'board-meetings.write-minutes',
            'updatedSectionBody' => 'board-meetings.write-minutes',
            'moveSection' => 'board-meetings.write-minutes',
            'useTemplate' => 'board-meetings.write-minutes',
            'carryFollowUp' => 'board-meetings.write-minutes',
            'reopenMinutes' => 'board-meetings.manage',
            'removeArchive' => 'board-meetings.write-minutes',
        ],
        // Old minutes (before the system): the secretary uploads them. Each method checks it again inside.
        'board.meetings.archive-import' => [
            'updatedFiles' => 'board-meetings.write-minutes',
            'saveRow' => 'board-meetings.write-minutes',
            'saveAll' => 'board-meetings.write-minutes',
            'dropRow' => 'board-meetings.write-minutes',
        ],
        // The composer re-checks message-templates.use itself; these name the permission at the door too.
        'messages.announcement-composer' => [
            'compose' => 'message-templates.use',
            'choose' => 'message-templates.use',
            'downloadEml' => 'message-templates.use',
        ],
        'activity-log.activity-log-report' => ['export' => 'activity-log.view'],
        // HR's email and WhatsApp templates. The component re-checks the permission itself.
        'mail-lists.check' => [
            'editRule' => 'mail-lists.manage',
            'saveRule' => 'mail-lists.manage',
            'queueMissing' => 'mail-lists.manage',
            'queueOne' => 'mail-lists.manage',
            'removeMember' => 'mail-lists.manage',
            'queueRemoval' => 'mail-lists.manage',
        ],
        'mail-lists.index' => [
            'addMember' => 'mail-lists.manage',
            'confirmMember' => 'mail-lists.confirm',
            'confirmEmail' => 'mail-lists.confirm',
            'confirmRemoval' => 'mail-lists.confirm',
            'confirmRemovalEmail' => 'mail-lists.confirm',
            'removeMember' => 'mail-lists.manage',
            'deleteList' => 'mail-lists.manage',
        ],
        // A message template filled in for a person found by the header search (checked again inside).
        'layout.global-search' => ['templatesFor' => 'message-templates.use'],
        'messages.template-manager' => [
            'edit' => 'message-templates.manage',
            'save' => 'message-templates.manage',
            'toggleActive' => 'message-templates.manage',
            'delete' => 'message-templates.manage',
        ],
        // saveAndSubmit writes the same draft as save(), then submits only when the
        // request's submit policy allows it.
        'recruitment.requests.create' => [
            'save' => 'recruitment-requests.manage',
            'saveAndSubmit' => 'recruitment-requests.manage',
        ],
        'recruitment.campaigns.index' => [
            'create' => 'recruitment-campaigns.manage',
            'beginScheduleEdit' => 'recruitment-campaigns.manage',
            'updateSchedule' => 'recruitment-campaigns.manage',
            'openCampaign' => 'recruitment-campaigns.manage',
            'closeCampaign' => 'recruitment-campaigns.manage',
            'beginDisable' => 'recruitment-campaigns.manage',
            'disableCampaign' => 'recruitment-campaigns.manage',
        ],
        'access-management.index' => [
            'saveEmployeeAccess' => 'access-management.manage-employees',
            'saveRolePermissions' => 'access-management.manage-permissions',
            'selectAllRolePermissions' => 'access-management.manage-permissions',
            'clearRolePermissions' => 'access-management.manage-permissions',
            'createRole' => 'access-management.manage-roles',
            'renameRole' => 'access-management.manage-roles',
            'deleteRole' => 'access-management.manage-roles',
        ],
        // edit() discloses a city into the modal, like the other basics modules.
        'basics.city-module' => ['edit' => 'project-basics.update'],
        'basics.city-table' => [
            'toggleItemStatusConfirmed' => 'project-basics.update',
            'exportExcel' => 'project-basics.export',
        ],
        'basics.contract-type-table' => ['delete' => 'project-basics.delete', 'exportExcel' => 'project-basics.export'],
        'basics.checklist-item-table' => ['delete' => 'project-basics.delete', 'exportExcel' => 'project-basics.export'],
        'basics.leave-type-table' => ['delete' => 'project-basics.delete', 'exportExcel' => 'project-basics.export'],
        'basics.job-level-table' => ['delete' => 'project-basics.delete', 'exportExcel' => 'project-basics.export'],
        'basics.department-table' => ['delete' => 'project-basics.delete', 'exportExcel' => 'project-basics.export'],
        'basics.course-category-table' => ['delete' => 'project-basics.delete', 'exportExcel' => 'project-basics.export'],
        'basics.annual-leave-rule-table' => ['delete' => 'project-basics.delete', 'exportExcel' => 'project-basics.export'],
        'basics.termination-reason-table' => ['delete' => 'project-basics.delete'],
        'program-management.program.create' => ['save' => 'programs.create'],
        'program-management.program.update' => ['save' => 'programs.update'],
        'program-management.program.index' => [
            'delete' => 'programs.delete',
            'toggleItemStatusConfirmed' => 'programs.update',
            'show' => 'programs.view',
        ],
        'program-management.program.detail' => [
            'delete' => 'programs.delete',
            'toggleItemStatusConfirmed' => 'programs.update',
        ],
        'program-management.center.center-create' => ['save' => 'centers.create'],
        'program-management.center.centers-table' => [
            'delete' => 'centers.delete',
            'toggleItemStatusConfirmed' => 'centers.update',
            'exportExcel' => 'centers.export',
        ],
        'position.position-create' => ['save' => 'positions.create'],
        'position.position-edit' => ['save' => 'positions.update', 'toggleCritical' => 'positions.mark-critical'],
        'position.position-table' => [
            'delete' => 'positions.delete',
            'toggleItemStatusConfirmed' => 'positions.update',
            'exportExcel' => 'positions.export',
        ],
        'employee.employee-create' => [
            'saveInformation' => 'employees.create',
            'saveDraftRecord' => 'employees.create',
            'autosaveDraft' => 'employees.create',
            'createDraftAndContinue' => 'employees.create',
            'positionOptionsForDraft' => 'employees.create',
            'programOptionsForDraft' => 'employees.create',
            'citiesForDraft' => 'employees.create',
            'canPickAnyDraftCity' => 'employees.create',
        ],
        'employee.employee-edit' => [
            'saveChecklist' => 'employees.update',
            'saveInformation' => 'employees.update',
            'saveDraftRecord' => 'employees.update',
            'autosaveDraft' => 'employees.update',
            'confirmDiscardDraftRecord' => 'employees.update',
            'discardDraftRecord' => 'employees.update',
            'saveEducation' => 'employees.update',
            'saveCourses' => 'employees.update',
            'saveExperience' => 'employees.update',
            'saveRelatives' => 'employees.update',
            'saveBadges' => 'badges.create',
            'saveAttachments' => 'employees.update',
            'removeAttachment' => 'employees.update',
            'removeEducation' => 'employees.update',
            'removeCourse' => 'employees.update',
            'removeExperience' => 'employees.update',
            'removeRelative' => 'employees.update',
            'addBadge' => 'badges.create',
            'removeBadge' => 'badges.create',
            'initiateReturn' => 'employees.update',
            'finalizeReturnCycle' => 'employees.update',
        ],
        // D4-I: the onboarding journey's own steps. Each method re-runs
        // EmployeePolicy::update (HR for the volunteer's city) before
        // OnboardingJourneys writes and logs the step.
        'employee.onboarding-journey-panel' => [
            'scheduleOrientation' => 'employees.update',
            'completeOrientation' => 'employees.update',
            'markCardHandedOver' => 'employees.update',
            'confirmReopen' => 'employees.update',
            'reopen' => 'employees.update',
            'scheduleManagerOrientation' => 'employees.update',
            'completeManagerOrientation' => 'employees.update',
            'chooseElectronicsDeliverer' => 'employees.update',
            // HR of the volunteer's city only (activeRoleIs('HR') + authorizedEmployee()); the account
            // is made, or its temporary password renewed, by EmployeeActivation.
            'createLoginAccount' => 'employees.update',
            'reissueTemporaryPassword' => 'employees.update',
        ],
        // Track 5: the Permissions Library page. Each method re-checks Entitlements::canManageLibrary (HR or
        // administrator active role); position links stay inside Position::inCity, job levels are administrators'.
        'entitlements.library' => [
            'save' => 'entitlements.manage-library',
            'toggleActive' => 'entitlements.manage-library',
            'deleteItem' => 'entitlements.manage-library',
            'addPosition' => 'entitlements.manage-library',
            'addJobLevel' => 'entitlements.manage-library',
            'removeLink' => 'entitlements.manage-library',
        ],
        // Track 5: a person's items on their profile. Each method re-checks Entitlements::canAssign (HR of the
        // person's city through EmployeePolicy::update, or the direct manager for a direct report).
        'employee.entitlements-panel' => [
            'add' => 'entitlements.assign',
            'markGranted' => 'entitlements.assign',
            'revoke' => 'entitlements.assign',
            'keep' => 'entitlements.assign',
        ],
        // Track 7: HR picks the policy documents a new volunteer must agree to; re-checked as HR on every call.
        'onboarding.required-policies' => [
            'setRequired' => 'employees.update',
            'setKind' => 'employees.update',
            // A policy kept as text from before the Policies folder (media_id null) only.
            'deleteTextOnly' => 'employees.update',
        ],
        // Renewal journey (DEC-09 increment 2): HR's renew/stop decision and
        // its undo. contracts.update is the coarse gate; each method re-runs
        // ContractPolicy::manageAutoRenew on the journey's contract (HR active
        // role, contracts.update, the contract in the user's city), and "stop"
        // writes auto_renew through ContractAutoRenewalService::setAutoRenew,
        // which checks the same policy again.
        'employee.renewal-journey-panel' => [
            'decideRenew' => 'contracts.update',
            'confirmStop' => 'contracts.update',
            'stop' => 'contracts.update',
            'confirmUndo' => 'contracts.update',
            'undo' => 'contracts.update',
        ],
        // DEC-09 increment 2: the exit journey's one own step (the optional
        // exit interview) and its undo. Each method re-runs
        // EmployeePolicy::update (HR for the volunteer's city) before
        // OffboardingJourneys writes and logs it.
        'employee.offboarding-journey-panel' => [
            'markExitInterviewHeld' => 'employees.update',
            'confirmReopen' => 'employees.update',
            'reopen' => 'employees.update',
        ],
        // B4: opens the read-only drawer; the method re-runs EmployeePolicy::view and
        // ::viewDirectory on the record inside the active city scope.
        'employee.employee-drawer' => ['open' => 'employees.view'],
        'employee.employee-table' => [
            'delete' => 'employees.delete',
            'toggleItemStatusConfirmed' => 'employees.update',
            'exportExcel' => 'employees.export',
        ],
        // The composer exposes one option load, one entitlement preview, and
        // the save itself on both screens; create additionally exposes the
        // draft-contract lookup that only makes sense when creating a new
        // contract (see ContractCreate::draftContractFor()).
        'contract.contract-create' => [
            'submit' => 'contracts.create',
            'reconcileOperation' => 'contracts.create', // X1-I: lookup by token, never writes
            'locationOptions' => 'contracts.create',
            'employeeSearchOptions' => 'contracts.create',
            'leavePreview' => 'contracts.create',
            'carryQuestion' => 'contracts.create', // L4: reads only, scoped to the caller's city
            'leavePreviewDetail' => 'contracts.create',
            'draftContractFor' => 'contracts.create',
        ],
        // The amendment page and the amendments card on a contract. Every one of
        // these re-runs ContractPolicy (amend / decideAmendment /
        // attachSignedAmendment) on the record, which is the HR-only and
        // city-scope control; the permission here is the coarse gate.
        'contract.contract-amend' => [
            'submit' => 'contracts.amend',
            'leavePreview' => 'contracts.amend', // returns null, reads nothing
            'carryQuestion' => 'contracts.amend', // returns null, reads nothing
            'leavePreviewDetail' => 'contracts.amend', // returns null, reads nothing
        ],
        'contract.contract-amendments' => [
            'askApprove' => 'contracts.amend',
            'approve' => 'contracts.amend',
            'askDiscard' => 'contracts.amend',
            'discard' => 'contracts.amend',
            'updatedSignedFiles' => 'contracts.amend',
        ],
        'contract.contract-edit' => [
            'submit' => 'contracts.update',
            'locationOptions' => 'contracts.update',
            'employeeSearchOptions' => 'contracts.update',
            'leavePreview' => 'contracts.update',
            'carryQuestion' => 'contracts.update', // L4: reads only, scoped to the caller's city
            'leavePreviewDetail' => 'contracts.update',
        ],
        // A renewal creates a contract. The permission here is the coarse
        // gate; ContractRenewModal re-reads the contract and runs the `renew`
        // policy on every one of these, which is what enforces city scope and
        // rejects a terminated source.
        'contract.contract-renew-modal' => [
            'open' => 'contracts.create',
            'renewAsIs' => 'contracts.create',
            'reconcileOperation' => 'contracts.create', // X1-I: lookup by token, never writes
            'renewWithEdit' => 'contracts.create',
        ],
        // Both auto-renew actions also run ContractPolicy::manageAutoRenew on
        // the specific contract (HR role, contracts.update, visible to the
        // caller), which is the city/record control; the permission here is
        // the coarse gate. The confirmed write normally arrives as a dispatched
        // event, so the in-method Gate is what holds on that path.
        // Opens the read-only drawer; the method re-runs ContractPolicy::view on the record.
        'contract.contract-drawer' => ['open' => 'contracts.view'],
        'contract.contracts-table' => [
            'delete' => 'contracts.delete',
            'exportExcel' => 'contracts.export',
            'confirmToggleAutoRenew' => 'contracts.update',
            'toggleAutoRenewConfirmed' => 'contracts.update',
        ],
        // The permission map is the coarse HTTP boundary. Each action also
        // runs JobPostPolicy so governorate HR remains inside its city scope.
        'recruitment.job-posts.editor' => [
            'saveDraft' => 'recruitment-job-posts.manage',
            'publish' => 'recruitment-job-posts.manage',
            'unpublish' => 'recruitment-job-posts.manage',
            'reloadLatest' => 'recruitment-job-posts.manage',
            'resetFromApprovedRequest' => 'recruitment-job-posts.manage',
        ],
        'recruitment.application-forms.editor' => [
            'addField' => 'recruitment-forms.manage',
            'addCustomField' => 'recruitment-forms.manage',
            'applyReferenceTemplate' => 'recruitment-forms.manage',
            'applyPublishedTemplate' => 'recruitment-forms.manage',
            'removeField' => 'recruitment-forms.manage',
            'moveField' => 'recruitment-forms.manage',
            'addOption' => 'recruitment-forms.manage',
            'removeOption' => 'recruitment-forms.manage',
            'setPreviewSection' => 'recruitment-forms.manage',
            'toggleSection' => 'recruitment-forms.manage',
            'setPreviewLocale' => 'recruitment-forms.manage',
            'saveDraft' => 'recruitment-forms.manage',
            'publish' => 'recruitment-forms.manage',
            'reloadLatest' => 'recruitment-forms.manage',
        ],
        'recruitment.public-links.manager' => [
            'generate' => 'recruitment-links.manage',
            'disable' => 'recruitment-links.manage',
            // Sets a link's expiry to the campaign's end; asks PublicRecruitmentLinkPolicy::update.
            'followCampaignEnd' => 'recruitment-links.manage',
            'addInvite' => 'recruitment-links.manage',
            'cancelInvite' => 'recruitment-links.manage',
            // Re-points the live address at the newest post and form; the
            // component also asks PublicRecruitmentLinkPolicy::update.
            'refreshVersions' => 'recruitment-links.manage',
        ],
        // Team 2's invite screen (also embedded in the publishing page). Each
        // action also runs RecruitmentCampaignInvitePolicy (campaign scope).
        'recruitment.campaigns.invites' => [
            'add' => 'recruitment-applicants.manage',
            'sendPending' => 'recruitment-applicants.manage',
        ],
        'recruitment.campaigns.invite-table' => [
            'cancelInvite' => 'recruitment-applicants.manage',
            'sendInvite' => 'recruitment-applicants.manage',
        ],
        // Opening a campaign on a seat. HiringCampaignService::create asks the
        // create policy for that seat (manage + request scope) under a lock.
        'recruitment.campaigns.create' => ['save' => 'recruitment-campaigns.manage'],
        // Every write goes through HiringCampaignService::act, which asks the
        // campaign policy (publish / update / manage, all campaigns.manage plus
        // request scope). editDetails opens that form, like beginScheduleEdit.
        'recruitment.campaigns.show' => [
            'launch' => 'recruitment-campaigns.manage',
            'act' => 'recruitment-campaigns.manage',
            'editDetails' => 'recruitment-campaigns.manage',
            'saveDetails' => 'recruitment-campaigns.manage',
        ],
        // Request lifecycle. Each re-resolves the request through visibleTo()
        // and asks RecruitmentRequestPolicy (submit / cancel / execute), whose
        // permission is the one named here; cancel is re-asked under a lock in
        // RecruitmentRequestSubmissionService.
        'recruitment.requests.details' => [
            'submit' => 'recruitment-requests.submit',
            'cancelRequest' => 'recruitment-requests.cancel',
            'executeNow' => 'recruitment-requests.manage',
        ],
        // boot() asks the directOpen policy (HR active role + this permission);
        // RecruitmentDirectOpenService re-derives the governorate boundary.
        'recruitment.requests.direct-open' => ['save' => 'recruitment-requests.direct-open'],
        // request() asks the update policy (manage + scope + ownership) on
        // every call, save included.
        'recruitment.requests.edit' => [
            'save' => 'recruitment-requests.manage',
            'saveAndSubmit' => 'recruitment-requests.manage',
        ],
        // Lifecycle actions: each re-loads the record, re-runs NewsAccess::canManage
        // and re-checks the item's derived state before writing.
        'news.news-table' => [
            'delete' => 'news.delete',
            'publishNow' => 'news.update',
            'unpublish' => 'news.update',
            'archive' => 'news.update',
            'restore' => 'news.update',
            'approve' => 'news.update', // HR-040: NewsAccess::canApprove re-checked inside
        ],
        // HR-040: HR approves / rejects a manager's pending item (NewsAccess::canApprove inside).
        'news.news-show' => [
            'approve' => 'news.update',
            'reject' => 'news.update',
        ],
        'employee.leave.all-leave-request-module' => [
            'create' => 'leaves.create', 'delete' => 'leaves.delete',
            'openDecision' => 'leaves.decide', 'submitDecision' => 'leaves.decide',
            'reconcileOperation' => 'leaves.decide', // X1-I: reads the request's state, decides nothing
        ],
        'employee.leave.all-leave-request-table' => [
            'delete' => 'leaves.delete', 'markAsReviewed' => 'leaves.review',
        ],
        'employee.leave.my-leave-request-table' => ['delete' => 'leaves.delete'],
        // 'edit' loads a balance record into the modal, before processSave().
        'employee.leave.emp-leave-balance-module' => [
            'processSave' => 'leaves.manage-balances',
            'edit' => 'leaves.manage-balances',
        ],
        'employee.leave.emp-leave-balance-table' => [
            'exportExcel' => 'leaves.export',
            'edit' => 'leaves.manage-balances',
        ],
        'badges.badges-table' => ['delete' => 'badges.delete'],
        'program-management.default-deliverable.default-deliverables-table' => [
            'delete' => 'checklists.manage', 'exportExcel' => 'checklists.manage',
        ],
        'archives.archived-files-module' => [
            'createFolder' => 'archives.create',
            'editPermissions' => 'archives.share',
            'savePermissions' => 'archives.share',
            'updatedFilesToUpload' => 'archives.create',
            'downloadFile' => 'archives.download',
            'previewFile' => 'archives.view',
            'confirmFileDeletion' => 'archives.delete',
            'confirmFolderDeletion' => 'archives.delete',
            'deleteItem' => 'archives.delete',
            'startEditingFolder' => 'archives.update',
            'saveEditedFolder' => 'archives.update',
            'startEditingFile' => 'archives.update',
            'saveEditedFile' => 'archives.update',
            // Replacing a policy's file with its new version (Policies folder only; the
            // folder role is re-checked, and the file must be a policy's).
            'startReplacePolicyFile' => 'archives.update',
            'updatedReplacementFile' => 'archives.update',
            'toggleUser' => 'archives.share',
            'toggleSelectAllVisible' => 'archives.share',
            // Roles and groups (FolderAccess). The folder role is re-checked in each one
            // (owner or editor); archives.share is the ceiling above it.
            'setUserRole' => 'archives.share',
            'addGroupShare' => 'archives.share',
            'removeGroupShare' => 'archives.share',
            'setGroupRole' => 'archives.share',
        ],
        'checklist-items.pending-returns' => ['markReceived' => 'checklists.receive'],

        // Project-basics lookup tables. create/edit open the modal and disclose
        // the record; save() is create-or-update and decides its own permission
        // in-method, so it appears under livewire_exempt instead.
        'basics.annual-leave-rule-module' => ['create' => 'project-basics.create', 'edit' => 'project-basics.update'],
        'basics.checklist-item-module' => ['create' => 'project-basics.create', 'edit' => 'project-basics.update'],
        'basics.contract-type-module' => [
            'create' => 'project-basics.create',
            'edit' => 'project-basics.update',
            'delete' => 'project-basics.delete',
        ],
        'basics.course-category-module' => ['create' => 'project-basics.create', 'edit' => 'project-basics.update'],
        'basics.department-module' => ['create' => 'project-basics.create', 'edit' => 'project-basics.update'],
        'basics.job-level-module' => ['create' => 'project-basics.create', 'edit' => 'project-basics.update'],
        'basics.leave-type-module' => ['create' => 'project-basics.create', 'edit' => 'project-basics.update'],
        'basics.termination-reason-module' => ['create' => 'project-basics.create', 'edit' => 'project-basics.update'],

        'program-management.center.centers-module' => ['create' => 'centers.create', 'edit' => 'centers.update'],
        'program-management.default-deliverable.default-deliverables-module' => [
            'create' => 'checklists.manage',
            'edit' => 'checklists.manage',
        ],
        // Streams the whole org directory to CSV; had no check of its own.
        'position.directory' => ['exportCsv' => 'positions.export'],

        // Each method re-resolves its record through the applicant scope and
        // asks the policy again; the permission here is only the outer wall.
        'recruitment.applicants.show' => [
            'beginStatusChange' => 'recruitment-applicants.change-status',
            'changeStatus' => 'recruitment-applicants.change-status',
            'beginArchive' => 'recruitment-applicants.archive-cv',
            'archiveCv' => 'recruitment-applicants.archive-cv',
            // Second step of beginStatusChange: raises the confirmation for
            // the decision already authorized there.
        ],
        // Tagging one application. Each method re-resolves it through
        // visibleTo() and asks the tag policy; a new name also needs
        // RecruitmentTagPolicy::create (manage-tags).
        'recruitment.applicants.application-tags' => [
            'attach' => 'recruitment-applicants.tag',
            'detach' => 'recruitment-applicants.tag',
            'createAndAttach' => 'recruitment-applicants.manage-tags',
        ],
        // Tagging a selection. Both ask the bulkTag policy; the ids are
        // re-scoped in RecruitmentTagService before any write.
        'recruitment.applicants.bulk-tags' => [
            'open' => 'recruitment-applicants.bulk-tag',
            'apply' => 'recruitment-applicants.bulk-tag',
        ],
        // The shared tag list. Every method asks RecruitmentTagPolicy, which
        // is manage-tags throughout; beginRename reads the tag into the form.
        'recruitment.applicants.tag-manager' => [
            'create' => 'recruitment-applicants.manage-tags',
            'beginRename' => 'recruitment-applicants.manage-tags',
            'rename' => 'recruitment-applicants.manage-tags',
            'delete' => 'recruitment-applicants.manage-tags',
            'restore' => 'recruitment-applicants.manage-tags',
        ],
        // The selection is re-scoped in RecruitmentApplicationStatusService,
        // which also asks the bulkReject policy itself.
        'recruitment.applicants.bulk-reject' => [
            'open' => 'recruitment-applicants.bulk-reject',
            'apply' => 'recruitment-applicants.bulk-reject',
        ],
        'recruitment.indicators.rules' => [
            'save' => 'recruitment-indicators.manage',
            'resetToDefaults' => 'recruitment-indicators.manage',
        ],
        // The interview evaluation indicators; every method runs authorizeManage() on the same permission.
        'recruitment.indicators.evaluation-catalogue' => [
            'edit' => 'recruitment-indicators.manage',
            'save' => 'recruitment-indicators.manage',
            'startNew' => 'recruitment-indicators.manage',
        ],
        // Opens the green / red indicator details of one application, read through
        // profileVisibleTo() and the view policy.
        'recruitment.applicants.index' => [
            'openIndicatorDetails' => 'recruitment-applicants.view-evaluations',
        ],
        'recruitment.applicants.notes' => [
            'addNote' => 'recruitment-applicants.add-notes',
            'confirmDelete' => 'recruitment-applicants.delete-notes',
            'deleteNote' => 'recruitment-applicants.delete-notes',
        ],
        'recruitment.applicants.applicant-profile-access' => [
            'addParticipant' => 'recruitment-applicants.manage',
            'removeParticipant' => 'recruitment-applicants.manage',
        ],
        'recruitment.applicants.application-review-panel' => [
            'addParticipant' => 'recruitment-applicants.manage',
            'removeParticipant' => 'recruitment-applicants.manage',
        ],
        'recruitment.applicants.bulk-review-participants' => [
            'open' => 'recruitment-applicants.manage',
            'apply' => 'recruitment-applicants.manage',
        ],
        'recruitment.applicants.application-flags' => [
            'create' => 'recruitment-applicants.tag',
            'discardFlag' => 'recruitment-applicants.tag',
            // The confirmation step before create(); asks the same tag policy.
            'reviewFlag' => 'recruitment-applicants.tag',
        ],
        // M5: adding a candidate by hand to a campaign with no application
        // stage. Both re-read the campaign through visibleTo() and ask
        // HiringCampaignPolicy::addCandidate (manage + view + request scope);
        // the service checks the mode and the window under a lock.
        'recruitment.applicants.add-candidate' => [
            'open' => 'recruitment-applicants.manage',
            'save' => 'recruitment-applicants.manage',
        ],
        'recruitment.interviews.calendar' => [
            'startScheduling' => 'recruitment-applicants.schedule-interviews',
            'continueScheduling' => 'recruitment-applicants.schedule-interviews',
        ],
        // Phase 2 Task 7. Each method re-resolves the interview through
        // RecruitmentInterview::visibleTo() and asks the policy (manage /
        // schedule, scope included) again; the service authorizes a third time.
        'recruitment.interviews.form' => ['save' => 'recruitment-applicants.schedule-interviews'],
        'recruitment.interviews.show' => [
            'beginCancel' => 'recruitment-applicants.schedule-interviews',
            'cancelInterview' => 'recruitment-applicants.schedule-interviews',
            'beginOutcome' => 'recruitment-applicants.schedule-interviews',
            'recordOutcome' => 'recruitment-applicants.schedule-interviews',
            'uploadAttachment' => 'recruitment-applicants.schedule-interviews',
            'discardAttachment' => 'recruitment-applicants.schedule-interviews',
        ],
        // Phase 2 Task 8. Each method re-resolves the interview and the
        // evaluation through the scoped query and asks the policy again; the
        // service authorizes a third time.
        'recruitment.interviews.evaluation-summary' => [
            'beginCorrect' => 'recruitment-applicants.correct-evaluations',
            'saveCorrection' => 'recruitment-applicants.correct-evaluations',
            'beginWithdraw' => 'recruitment-applicants.correct-evaluations',
            'withdraw' => 'recruitment-applicants.correct-evaluations',
            'closeEvaluations' => 'recruitment-applicants.schedule-interviews',
            'beginNote' => 'recruitment-applicants.add-notes',
            'addNote' => 'recruitment-applicants.add-notes',
        ],
        // Phase 2 Task 9. Each method re-resolves the offer through the scoped
        // query and asks the policy (manage: permission + scope +
        // canViewSalary) again; the service authorizes a third time.
        'recruitment.offers.form' => ['save' => 'recruitment-applicants.manage-offers'],
        'recruitment.offers.revise' => ['save' => 'recruitment-applicants.manage-offers'],
        'recruitment.offers.show' => [
            'beginSend' => 'recruitment-applicants.manage-offers',
            'send' => 'recruitment-applicants.manage-offers',
            'beginResponse' => 'recruitment-applicants.manage-offers',
            'recordResponse' => 'recruitment-applicants.manage-offers',
            'beginCancel' => 'recruitment-applicants.manage-offers',
            'cancelOffer' => 'recruitment-applicants.manage-offers',
            'uploadResponseEvidence' => 'recruitment-applicants.manage-offers',
            'discardResponseEvidence' => 'recruitment-applicants.manage-offers',
        ],
        // Phase 2 Task 10. save() re-resolves the offer through the scoped
        // query and asks the policy (convert) again; the service authorizes a
        // third time, and again for the employee it creates or links.
        // confirmHire() only asks first (a confirm dialog that runs save()).
        'recruitment.offers.convert' => [
            'confirmHire' => 'recruitment-applicants.convert-hires',
            'save' => 'recruitment-applicants.convert-hires',
            // HR only, on a converted offer; asks EmployeePolicy::update on the new employee.
            'createLoginAccount' => 'recruitment-applicants.convert-hires',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Reviewed Livewire actions that need no middleware permission
    |--------------------------------------------------------------------------
    |
    | Every public method on a Livewire component is callable over HTTP with
    | arbitrary arguments, whether or not the page renders a button for it.
    | ActiveLivewirePermissionMiddleware only checks methods listed in
    | 'livewire' above and lets everything else through, so an unlisted action
    | is unprotected *and* silent about it.
    |
    | LivewireMutationCoverageTest turns that silence into a build failure:
    | every public action written in app/Livewire must appear either in
    | 'livewire' above or here. This list is therefore a record of decisions,
    | not a bypass — each group below says why the middleware layer adds
    | nothing, and in most cases the real control (a Gate call, a scoped query,
    | or a route middleware) is stronger than a permission name would be.
    |
    | Adding a method here without a reason defeats the entire mechanism.
    |
    */

    'livewire_exempt' => [
        // The board's meeting page: a member's request to be excused is checked inside (a current member,
        // on a meeting still ahead, for themselves only); there is no permission a member holds.
        // withdrawAbsence: the member's own pending request. markFollowUp: the secretary, the chair, or the person the row
        // waits on, checked inside (the owner holds no permission).
        'board.meetings.show' => ['requestAbsence', 'withdrawAbsence', 'setMode', 'markFollowUp'],
        // A new date clears the earlier "same week" answer; form state only.
        'board.meetings.index' => ['updatedStartsAt'],
        // "About me" on a profile: edit() and save() refuse anyone but the person themself (isSelf);
        // the tag and suggestion actions change the open form only, and cancel closes it.
        'employee.about-me' => ['edit', 'cancel', 'addTag', 'removeTag', 'toggleSuggestion', 'save'],
        // The lazy panel's empty placeholder; the panel checks Entitlements::canAssign itself.
        'employee.entitlements-panel' => ['placeholder'],
        // Read only: the position's current holders, for HR who may open the positions page (checked inside).
        'position.current-holders' => ['openCurrentHolders'],
        // Reports: each page is opened by mayView() (several permissions or a role, no single
        // name), and export() asks mayView() again before building the file. Clearing filters
        // writes nothing.
        'reports.leave-report' => ['export'],
        'reports.leaving-reasons' => ['export', 'clearFilters'],
        'reports.position-vacancies' => ['export', 'clearFilters'],
        'reports.profile-completeness' => ['export'],
        'reports.recruitment-funnel' => ['export'],
        'reports.training' => ['export'],
        // UI-only: going back, closing, or a changed field in the composer; nothing is sent or saved.
        'messages.announcement-composer' => ['back', 'close', 'updatedSignature', 'updatedValues', ...$closeGuard],
        // The probation review is gated by ProbationReviewPolicy (the direct manager, city HR when nobody runs the position), on mount, on send() and again in ProbationReviews::request(); there is no permission to name.
        'probation.review' => ['send'],
        // Track 7: the manager's session is gated by OnboardingJourneys::canRunManagerOrientation (direct manager, city HR as fallback) on mount and on every action, and again inside the service.
        'onboarding.manager-session' => ['schedule', 'complete'],
        // Track 5: open / close a form or an item's defaults on the library page; they write nothing, and each re-checks canManageLibrary.
        'entitlements.library' => ['newItem', 'edit', 'cancelEdit', 'open', 'close'],
        // Track 7: the volunteer acknowledges only for their own employee (never an id from the browser); the document must be one HR marked as required.
        'onboarding.policies' => ['acknowledge'],
        // A policy's page: agree() writes only for the signed-in user's own employee, and only when an
        // agreement is due (a required policy the employee agreed to an earlier version of, or a
        // new volunteer's); every employee reads the policies, so no permission.
        'policies.show' => ['agree'],
        // The Policies folder page: each action re-checks PolicyFolder::canManage (authorizeManage);
        // cancelReplace only clears the open form.
        'policies.index' => ['updatedNewPolicy', 'startReplace', 'cancelReplace', 'updatedReplacement', 'remove'],
        // The chat: every signed-in employee may use it, so no permission. Each
        // action is self-scoped instead: ChatConversationPolicy (membership only,
        // no role exception) is checked on the conversation inside the action
        // and in render, and the services re-check it. The rest is UI state.
        'chat.dock' => [
            'restore', 'openConversation', 'startWith', 'toggle', 'minimize', 'close',
            'toggleLauncher', 'showPeople', 'showChats', 'onUpdated',
            // The viewer's own sound setting only.
            'showSettings', 'toggleSound',
            // Opens a private chat with someone from the same messageable list as the new-chat picker.
            'startWithEmployee',
        ],
        // seen(): the viewer's own read marker, in a chat they are a member of.
        'chat.window' => ['send', 'loadOlder', 'onUpdated', 'seen'],
        'chat.page' => ['select', 'startWith', 'onUpdated'],
        'chat.header-button' => ['onUpdated'],
        // UI-only: close the day dialog; the page itself needs attendance.view (route and mount).
        // updatedMonth: a changed month re-reads the roster through Roster, which scopes it to the viewer.
        'attendance.timesheets' => ['closeDay', 'closeMonth', 'shiftMonth', 'toggleGroup', 'updatedMonth'],
        // UI-only: forget the chosen file; the page itself needs attendance.manage (route and mount).
        'attendance.upload' => ['cancel'],
        // UI-only: clears the employees tab's search and filters; render() rechecks employees.view.
        'program-management.program.program-employees' => ['resetFilters'],
        // UI-only: open or clear the form; the page itself needs message-templates.manage (route and mount).
        'messages.template-manager' => ['newTemplate', 'resetForm'],
        // Closes the device edit row; writes nothing.
        'attendance.devices' => ['cancelEdit', 'hideKey'],
        // Which group, which list's members, and the search are what the page shows to every employee; they write nothing.
        'mail-lists.index' => ['setCategory', 'openList', 'closeList'],
        'mail-lists.check' => ['cancelRule'],
        // Basic Settings only picks which tab to show (an allowed one); each tab is a module with its own guards.
        'basics.basic-settings' => ['tabs', 'setTab'],
        // Form-only resets. Persistence rechecks role, grade and subtree in the draft service.
        'recruitment.requests.create' => ['updatedDataRequestType', 'updatedDataPositionId', 'updatedDataCityId', 'updatedDataRecruitmentReason'],
        // The same resets, inherited from Create (Edit pins the type back to
        // the stored one). save() re-asks the update policy.
        'recruitment.requests.edit' => ['updatedDataRequestType', 'updatedDataPositionId', 'updatedDataCityId', 'updatedDataRecruitmentReason'],
        // Form-only resets of dependent pickers; boot() asks the directOpen
        // policy on every request and the service refuses anything outside
        // the governorate boundary on save.
        'recruitment.requests.direct-open' => [
            'updatedDataRequestType', 'updatedDataPositionId', 'updatedDataCityId',
            'updatedDocumentationActualRequesterUserId',
        ],
        // askForChanges / askToReject / cancelChangeRequest only open or close
        // the second step of the decision panel (component state). decide()
        // needs a different permission per action (approve / reject /
        // request-changes), so no single name fits: it resolves the step this
        // user is waited on for, and RecruitmentApprovalService asks the
        // matching policy under a row lock before writing.
        // addComment (M3): the accountants of the request's city add notes by
        // position and hold no permission to name here; it re-resolves the
        // request through visibleTo() and asks RecruitmentRequestPolicy::comment.
        'recruitment.requests.details' => ['askForChanges', 'askToReject', 'cancelChangeRequest', 'decide', 'addComment'],
        // View switch, validated against the views this user's counts allow;
        // rows still come from the visibleTo() query.
        'recruitment.requests.index' => ['setRequestView'],
        // Display state only (collapsed rows, view, density, vacant filter);
        // boot() and render() ask the create policy and the tree comes from
        // RecruitmentScopeResolver.
        'recruitment.requests.team-staffing' => [
            'toggle', 'expandAll', 'collapseAll', 'toggleVacantOnly', 'setView', 'toggleDensity',
        ],
        // Close an open panel; they clear component state and touch no record.
        // refreshAssessment is an empty listener: it re-renders through the same scoped query.
        'recruitment.applicants.show' => ['cancelStatusChange', 'cancelArchive', 'refreshAssessment'],
        // Reviewer access is checked by policy and the review service for each saved assessment.
        'recruitment.applicants.application-review-panel' => ['saveReview', 'reloadReview'],
        'recruitment.applicants.bulk-review-participants' => ['cancel'],
        'recruitment.applicants.application-flags' => ['updatedCategory'],
        // Filter clicks on the status / endorsement counters; render() asks
        // viewAny and counts through visibleTo().
        // The governorate filter and its options narrow the campaign list built from cityOptions() for the viewer.
        'recruitment.applicants.index' => ['filterByStatus', 'filterByEvaluationRecommendation', 'refreshCounts', 'campaignGovernorateOptions', 'updatedCampaignGovernorate'],
        // A changed city clears the chosen participant; form state only.
        'recruitment.applicants.applicant-profile-access' => ['updatedParticipantCity'],
        'recruitment.campaigns.index' => ['filterByStatus'],
        // cancelRename clears the rename form (component state only).
        'recruitment.applicants.tag-manager' => ['cancelRename'],
        // refreshTags re-renders through the same scoped lookup.
        'recruitment.applicants.application-tags' => ['refreshTags'],
        // cancel closes the panel; open/apply are mapped.
        'recruitment.applicants.bulk-tags' => ['cancel'],
        // refreshNotes only re-renders, through the same scoped query as the first render.
        'recruitment.applicants.notes' => ['cancelDelete', 'refreshNotes'],
        // Re-render through the same scoped query; they write nothing.
        // selectTable() reads ids through the same scoped, filtered query.
        // executeAction/executeItemAction authorize their action code by policy.
        'recruitment.applicants.application-table' => [
            'refreshDecisions', 'refreshFlags', 'refreshReviewAccess', 'selectTable', 'executeAction', 'executeItemAction',
            // Filter changes and the tag refresh: they clear the selection and
            // reset the page; rows still come from query() -> visibleTo().
            'refreshTags', 'filterByStatus', 'updatedStageStatus', 'updatedCampaignFilter', 'updatedEvaluationRecommendation',
            'updatedGovernorateFilter',
        ],
        'recruitment.applicants.bulk-reject' => ['cancel'],
        // Phase 2 Task 7. Form-only state: the participant list is validated
        // user by user (exists, active) by the scheduling service on save,
        // which is the mapped action. closePanel clears component state only.
        'recruitment.interviews.form' => ['addParticipant', 'removeParticipant'],
        // dismissPanel closes the action popup: component state only.
        // refreshEvaluationDue is an empty listener: it only re-renders.
        'recruitment.interviews.show' => ['dismissPanel', 'refreshEvaluationDue', ...$closeGuard],
        // Lane paging (capped at 500) and filter reset; every lane is read
        // through RecruitmentInterview::visibleTo().
        'recruitment.interviews.board' => ['showMore', 'clearFilters'],
        // Campaign pages: the listeners re-read the campaign that mount()
        // authorized with the view policy (the model id is locked);
        // cancelDetails refills the form from the scoped resolve().
        'recruitment.campaigns.publishing-hub' => ['refreshCampaignStatus'],
        'recruitment.campaigns.show' => ['cancelDetails', 'refreshAfterLinkChange'],
        // Same listeners on the link manager; useCampaignExpiry resets the
        // expiry field to the campaign's own end date (form state only).
        'recruitment.public-links.manager' => ['refreshCampaign', 'refreshCampaignStatus', 'useCampaignExpiry'],
        // Month navigation; re-renders through the same visibleTo() query.
        'recruitment.interviews.calendar' => ['previousMonth', 'nextMonth', 'thisMonth', 'cancelScheduling', 'updatedCampaignId'],
        // Phase 2 Task 8. save() writes the caller's OWN evaluation, which
        // needs no permission — the grant is being a current participant in a
        // reviewer role, checked by the evaluate policy in the component and
        // again, under a row lock, in RecruitmentInterviewEvaluationService.
        // reload() only re-reads the caller's own row.
        // reviewRevision raises the confirmation before save(), after the same evaluate policy.
        'recruitment.interviews.evaluation-form' => ['save', 'reload', 'reviewRevision'],
        // dismissPanel closes the action popup (component state only);
        // refreshEvaluations re-renders through the same scoped query and
        // writes nothing.
        'recruitment.interviews.evaluation-summary' => ['dismissPanel', 'refreshEvaluations', ...$closeGuard],
        // Phase 2 Task 9. Clears panel state only.
        'recruitment.offers.show' => ['closePanel', ...$closeGuard],
        // M5: the add-candidate popup's close guard; open/save are mapped.
        'recruitment.applicants.add-candidate' => [...$closeGuard],
        // M5: choosing a seat preselects the audience; form state only, the
        // mapped save re-checks everything.
        'recruitment.campaigns.create' => ['updatedVacancyId', 'updatedLinkMode'],
        // Phase 2 Task 10. The post-hire message's buttons: redirects only,
        // after re-resolving the offer through the scoped query; the employee
        // and contract edit pages check their own permissions.
        'recruitment.offers.convert' => ['openEmployee', 'openContract'],
        // P5: picking the contract type narrows the work type in the form's own
        // state; nothing is written until save.
        'recruitment.offers.form' => ['updatedContractTypeId'],
        'recruitment.offers.revise' => ['updatedContractTypeId'],

        // --- Authentication -------------------------------------------------
        // Reached before a session exists, or acting only on the caller's own
        // account. A permission check would be meaningless: there is no active
        // role yet. Login is rate limited per account and per IP.
        'auth.login' => ['login', 'updatedEmail'],
        'auth.register' => ['register'],
        'auth.forgot-password' => ['sendPasswordResetLink'],
        'auth.reset-password' => ['resetPassword'],
        'auth.confirm-password' => ['confirmPassword'],
        'auth.verify-email' => ['sendVerification', 'logout'],
        // switchTo() calls User::setActiveRole(), which aborts unless the role
        // is already assigned to this user; it grants nothing new.
        'auth.role-switcher' => ['switchTo', 'refreshRoles'],
        'settings.password' => ['updatePassword'],
        // The caller's own notification preferences and devices: every device
        // action goes through auth()->user()->pushSubscriptions(), so another
        // user's id is a 404; sendTest is throttled per user.
        'settings.notification-settings' => ['devices', 'removeDevice', 'renameDevice', 'sendTest', 'setDeviceEnabled', 'setDeviceUrgentOnly', 'testDevice',
            // Livewire's own updated* hooks for the nested prefs / matrix / working days; each validates and saves only this user's row.
            'updatedMatrix', 'updatedPrefs', 'updatedWorkingDays'],

        // --- Confirmation dialogs -------------------------------------------
        // These only render a "are you sure?" prompt. The action it confirms
        // is the mapped one (delete / toggleItemStatusConfirmed), and that is
        // where the permission and the policy check live.
        'badges.badges-table' => ['confirmDelete'],
        'recruitment.campaigns.invite-table' => ['confirmCancel'],
        'basics.annual-leave-rule-table' => ['confirmDelete'],
        'basics.checklist-item-table' => ['confirmDelete'],
        'basics.city-table' => ['confirmToggleItemStatus'],
        'basics.contract-type-table' => ['confirmDelete'],
        'basics.course-category-table' => ['confirmDelete'],
        'basics.department-table' => ['confirmDelete'],
        'basics.job-level-table' => ['confirmDelete'],
        'basics.leave-type-table' => ['confirmDelete'],
        'basics.termination-reason-table' => ['confirmDelete'],
        // Holidays are set by national HR and by program managers, who hold no
        // project-basics permission: every action checks HolidayProjects
        // (who may change which holiday) in the component itself.
        'basics.holiday-table' => ['confirmDelete', 'delete'],
        // updatedPaginators (not a dialog) stores the caller's own page
        // position in their own session (the key includes auth()->id()); the
        // rows still come from query(), which applies Contract::scopeVisibleTo.
        // B3 list states: view state / text only, no writes.
        // B4: setPreset / clearAll / removeChip / dismissStateNotice change only the caller's
        // own view state (setPreset also 403s a preset the active role may not use); every
        // row still comes from query() -> Contract::scopeVisibleTo. The rest is display text.
        // B4-D saved views: saveView / applyView / renameView / deleteView / savedViews touch only
        // the caller's OWN saved_table_views rows (every query is scoped by auth id, this table and
        // the active role context; another user's id is a 404). They store table state only (search,
        // filters, sort, per-page, columns), never rows or pay, and applyView re-runs the table's
        // sanitizing, so rows still come from query().
        'contract.contracts-table' => [
            'saveView', 'applyView', 'renameView', 'deleteView', 'savedViews',
            'confirmDelete', 'updatedPaginators', 'updatedPerPage', 'updatedRemembersTableState', 'clearAllFilters',
            'renderEmptyState', 'retryLoad', 'stateAnnouncement', 'setPreset', 'clearAll', 'removeChip',
            'dismissStateNotice', 'canClearAll', 'activeFilterChips', 'cardView',
        ],
        // Closing the read-only drawer only clears its own locked id.
        'contract.contract-drawer' => ['close'],
        // confirm* only open the confirm dialog (each still 403s an item the caller may not
        // manage); setStateFilter / clearAllFilters change the caller's own view state and only
        // narrow query(); renderEmptyState / stateAnnouncement / cardView render text;
        // retryLoad re-renders. No writes.
        'news.news-table' => [
            'confirmDelete', 'confirmPublishNow', 'confirmUnpublish', 'confirmArchive', 'confirmApprove',
            'setStateFilter', 'clearAllFilters', 'renderEmptyState', 'stateAnnouncement', 'cardView', 'retryLoad',
        ],
        'position.position-table' => ['confirmDelete', 'confirmToggleItemStatus'],
        'program-management.center.centers-table' => ['confirmDelete', 'confirmToggleItemStatus'],
        'program-management.default-deliverable.default-deliverables-table' => ['confirmDelete'],
        'program-management.program.detail' => ['confirmDelete', 'confirmToggleItemStatus'],
        'program-management.program.index' => ['confirmDelete', 'confirmToggleItemStatus', 'loadMore'],
        'employee.employee-table' => [
            'confirmDelete', 'confirmToggleItemStatus',
            'saveView', 'applyView', 'renameView', 'deleteView', 'savedViews', // B4-D saved views: own rows only, see contract.contracts-table
            // X2-I lifecycle hooks: Livewire refuses direct calls to updated*.
            // They only start an anonymous lookup attempt (TaskTelemetry).
            'updatedGlobalSearch', 'updatedSearch',
            'clearAllFilters', 'renderEmptyState', 'retryLoad', 'stateAnnouncement', // B3: view state / text only
            // B4: setView / clearAll / removeChip / dismissStateNotice change only the caller's own
            // view state (setView falls back to Active for a view the role may not use); rows still
            // come from query(). The rest is display text or an Alpine expression.
            'setView', 'clearAll', 'removeChip', 'dismissStateNotice', 'canClearAll', 'activeFilterChips',
            'cardView', 'rowClickAction', 'canUseInactiveView', 'canUseIncompleteView', 'effectiveView',
            'updatedPaginators', 'updatedPerPage', 'updatedRemembersTableState',
        ],
        // Closing the read-only drawer only clears its own id.
        'employee.employee-drawer' => ['close'],

        // --- X2-I task telemetry --------------------------------------------
        // dehydrateTracksTaskAttempt is a Livewire lifecycle hook: dehydrate*
        // cannot be called from the browser. It only flags an anonymous
        // attempt as having met a validation error (TracksTaskAttempt).
        'contract.contract-create' => ['dehydrateTracksTaskAttempt', 'mountRemembersReturnTo', // C2 lifecycle hook (Livewire refuses direct calls to mount*): reads ?from through SafeReturn, writes nothing
        ],

        // --- Authorized inside the method -----------------------------------
        // save() is create-or-update, so a single permission name in the
        // middleware map would be wrong in one direction or the other. Each of
        // these calls authorizeActivePermission() with the correct permission
        // for the branch it is taking, which the middleware cannot do.
        'basics.annual-leave-rule-module' => ['save', ...$closeGuard],
        'basics.checklist-item-module' => ['save', ...$closeGuard],
        'basics.contract-type-module' => ['save', ...$closeGuard],
        'basics.course-category-module' => ['save', ...$closeGuard],
        'basics.department-module' => ['save', ...$closeGuard],
        'basics.job-level-module' => ['save', ...$closeGuard],
        'basics.leave-type-module' => ['save', ...$closeGuard],
        'basics.termination-reason-module' => ['save', ...$closeGuard],
        'basics.holiday-module' => ['create', 'createOn', 'edit', 'save', 'selectGovernorate', ...$closeGuard],
        // choose() records the caller's own request for their own birthday;
        // decide() is refused unless the caller holds the volunteer's
        // direct-manager position (BirthdayHoliday::canDecide).
        'employee.leave.birthday-holiday-card' => ['choose', 'decide'],
        // save() writes only cities.hr_hotline (the ID card's emergency number,
        // A2D-Q7) after its own project-basics.update check.
        'basics.city-module' => ['save', ...$closeGuard],
        // Each re-reads the employee by its locked id and runs the
        // digital-id.manage or digital-id.report-lost gate (DigitalIdPolicy)
        // against the request's active role. A permission name would be wrong:
        // reportLost belongs to the card's owner, who holds no HR permission,
        // and manage is city-scoped HR, which a permission cannot express.
        'employee-cards.manage-digital-id' => ['reissue', 'disable', 'enable', 'reportLost'],
        // saveDraft() and publish() authorize before writing (NewsAccess::canCreate
        // for a new item, canManage for the edited one). openPreview() runs the same
        // check, then only validates and renders: it never writes; closePreview()
        // only hides it. The updatedForm* hooks only clear dependent form
        // selections; they neither read a record nor persist data. Tags are added
        // and removed in the browser only (an entangled array), no server method.
        'news.news-create' => ['saveDraft', 'publish', 'openPreview', 'closePreview',
            'updatedFormAudienceType', 'updatedFormType', 'updatedFormPublishMode',
            'mountRemembersReturnTo', // C2 lifecycle hook (Livewire refuses direct calls to mount*): reads ?from through SafeReturn, writes nothing
        ],
        // The details page / preview is read-only. updatedLocale() is UI-only:
        // it clamps the article language to en|ar for the preview switch; the
        // item was authorized in mount() (NewsAccess) and is #[Locked].
        // confirmApprove / confirmReject only open the confirmation (HR-040).
        'news.news-show' => ['updatedLocale', 'confirmApprove', 'confirmReject'],
        // Also runs assertCityIsAuthorized() and a Gate check on the city.
        'program-management.center.centers-module' => ['save', ...$closeGuard],
        'program-management.default-deliverable.default-deliverables-module' => ['save', ...$closeGuard],
        // Each calls authorizeActivePermission() plus a LeaveRequestPolicy
        // check on the specific record, which is the stronger control.
        'employee.leave.my-leave-request-module' => $ownLeaveRequestActions = [
            'create', 'edit', 'processSave', 'confirmSave', 'openDetails',
            'reconcileOperation', // X1-I: lookup by the form's token; authorizes leaves.create in the method
            'closeDetails', 'selectedLeave', 'submittedLeave', 'refreshCounts', 'setActiveTab',
            // B3: list states. resetStatusFilter only sets the tab to "all" (a filter on the
            // caller's own requests); retryLoad re-renders and writes nothing.
            'resetStatusFilter', 'retryLoad',
            // Only resets form.type to "day" when an own non-annual balance is picked.
            'updatedFormLeaveBalanceId',
            // Read-only, self-scoped: prices the typed window against a balance
            // of the signed-in employee's own active contract; writes nothing.
            'leaveImpact',
            // Guided form: read-only and self-scoped. leaveChoices/activeCategory list
            // LeaveEligibility::requestableBalances() for the signed-in employee;
            // requestPeriod formats the typed dates; updatedLeaveCategory only sets
            // form.leave_balance_id to one of those balances (the save validates it again).
            'leaveChoices', 'activeCategory', 'requestPeriod', 'updatedLeaveCategory',
            // Closing the details dialog only runs closeDetails(); writes nothing.
            'updatedDetailsModal',
            ...$closeGuard,
            'dehydrateTracksTaskAttempt', // X2-I lifecycle hook, see contract.contract-create
            'mountRemembersReturnTo', // C2 lifecycle hook (Livewire refuses direct calls to mount*): reads ?from through SafeReturn, writes nothing
        ],
        // The new-request dialog of the team calendar and the dashboard tile
        // extends MyLeaveRequestModule: the same actions with the same checks.
        // createOn() only runs create() and prefills the start date; the save
        // validates the dates again.
        'employee.leave.leave-request-dialog' => [...$ownLeaveRequestActions, 'createOn'],
        'employee.leave.all-leave-request-module' => [
            'edit', 'show', 'processSave', 'confirmSave', 'confirmDelete',
            'closeDecision', 'closeDetails', 'refreshCounts', 'setActiveTab',
            'resetStatusFilter', // B3: sets the tab to "all"; a view filter only
            'updatedFormEmployeeId',
            // Meeting 19/11: a date change re-reads the alternatives for the form's
            // own employee (targetEmployee keeps HR to its cities) and may clear the choice; no writes.
            'updatedForm',
            // Closing the details dialog only runs closeDetails(); leaveTypeCards
            // prices the balances already loaded for the authorized form; no writes.
            'updatedShowModal', 'leaveTypeCards',
            ...$closeGuard,
            'dehydrateTracksTaskAttempt', // X2-I lifecycle hook, see contract.contract-create
            'mountRemembersReturnTo', // C2 lifecycle hook (Livewire refuses direct calls to mount*): reads ?from through SafeReturn, writes nothing
        ],
        'employee.leave.emp-leave-balance-module' => ['confirmSave', ...$closeGuard],
        // B3 HasScreenListStates: clearAllFilters resets search/filters/tab (view state only),
        // renderEmptyState and stateAnnouncement render text, retryLoad re-renders. No writes.
        // G-B-4: cardView only names the phone card's Blade view; rows still come from query().
        // confirmCancel / cancelLeave (HR-027): LeaveRequestPolicy::cancel (the employee, or HR in
        // scope holding leaves.update) is checked in confirmCancel and again under the row lock in
        // LeaveRequestReview::cancel(); an employee holds no permission to name.
        'employee.leave.all-leave-request-table' => [
            'edit', 'confirmDelete', 'confirmHrReview', 'refreshTable', 'setStatusFilter',
            'clearAllFilters', 'renderEmptyState', 'retryLoad', 'stateAnnouncement', 'cardView',
            'confirmCancel', 'cancelLeave',
        ],
        'employee.leave.my-leave-request-table' => ['edit', 'confirmDelete', 'setStatusFilter', 'clearAllFilters', 'renderEmptyState', 'retryLoad', 'stateAnnouncement', 'cardView', 'confirmCancel', 'cancelLeave'],
        'employee.leave.emp-leave-balance-table' => ['clearAllFilters', 'renderEmptyState', 'retryLoad', 'stateAnnouncement', 'cardView'],
        // B3: read-only lists of the caller's own checklist rows; retryLoad re-renders only.
        'checklist-items.all-items' => ['retryLoad'],
        // Hand-over page: opened by User::canHandOutItems (checklists.deliver, or IT by
        // position, or named in the city's delivery list), not by one permission.
        // markDelivered goes through ChecklistWorkflow, which only matches a row whose
        // delivered_id is the signed-in person and still pending.
        'checklist-items.pending-items' => ['retryLoad', 'markDelivered'],
        'checklist-items.pending-returns' => ['retryLoad'],
        'checklist-items.done-requests-table' => ['clearAllFilters', 'renderEmptyState', 'retryLoad', 'stateAnnouncement'],
        // A record read, not a state toggle: it takes a caller-supplied
        // employee id. It authorizes EmployeePolicy::viewDirectory on that id,
        // and the drawer re-checks on every render, so a role switch or a
        // former employee drops back to a uniform not-found (access-policy.md
        // §4.4). The middleware could only add positions.view, which every
        // role already holds and which says nothing about the record.
        'position.profile-drawer' => ['openProfile'],

        // --- Scoped to the caller -------------------------------------------
        // These resolve their subject from auth() and never accept a
        // caller-supplied owner id, so there is no cross-user surface for a
        // permission to protect.
        'dashboard.employee-notes-card' => [
            'addText', 'createNote', 'toggleDone', 'updateContent', 'delete', 'restoreNote', 'retryLoad',
            'placeholder', // prompt 4: renders the dashboard tile's loading skeleton, reads nothing
        ],
        'notifications.dropdown' => [
            'markAsRead', 'markAllAsRead', 'openNotification', 'refreshList', 'safeNotificationUrl',
            'retryLoad', // B3: re-renders the read-only list; marks nothing read
        ],
        'notifications.index' => [
            'markAsRead', 'markAllAsRead', 'openNotification', 'refreshList', 'safeNotificationUrl',
            'retryLoad', // B3: re-renders the read-only list; marks nothing read
        ],
        'notifications.counter' => ['updateCount', 'syncCount'],
        // D3 / DEC-08 feedback form: every signed-in role may send feedback, so
        // there is no permission to check. open() only shows the dialog;
        // submit() aborts for a guest, validates, is rate limited per user, and
        // writes one row owned by the caller whose role, language and page are
        // derived on the server (InAppFeedbackRecorder). Reading is separate.
        'feedback.feedback-form' => ['open', 'submit', ...$closeGuard],
        // D3 reading list: boot() runs Gate feedback.read (User::canReadFeedback)
        // on every request; a permission name here would be wrong, since
        // hasActivePermission() says yes to HR-SYR. updatedCategory is a
        // lifecycle hook that only changes the filter.
        'feedback.feedback-index' => ['updatedCategory'],
        // toggleFavourite/moveFavourite (prompt 9) write only the caller's own
        // navigation_preferences row, and only ids of the active role's menu
        // (NavigationMemory, Navigation::shortcuts); nothing else is accepted.
        'layout.sidebar' => ['toggle', 'close', 'refreshCounts', 'toggleFavourite', 'moveFavourite'],
        // D2 phone bar: re-renders its own links and the inbox count (WorkInbox, scoped to the caller).
        // refreshBar (prompt 10) only re-renders after the picker changed the caller's own shortcuts.
        'layout.bottom-nav' => ['refreshInbox', 'refreshBar'],
        // Prompt 10 phone bar picker: setSlot/resetBar write only the caller's own
        // navigation_preferences row, and only shortcuts the active role may use
        // (BottomBar::options: Home, My profile, the role's menu pages and New actions).
        'layout.bottom-bar-picker' => ['setSlot', 'resetBar'],

        // --- Component-state only -------------------------------------------
        // Tab switches, wizard steps, modal open/close, filter changes, zoom
        // and pagination controls. They mutate Livewire properties, never the
        // database, and the page they belong to is already route-gated.
        'access-management.index' => [
            'showTab', 'selectRole', 'selectUser', 'showAssignedUsers', 'clearSearch',
            'employeeAccessIsDirty', 'updatedSearch', 'updatedRoleFilter',
            'updatedStatusFilter', 'updatedEmployeeRoleIds',
        ],
        'archives.archived-files-module' => [
            'loadContent', 'addFilter', 'removeFilter', 'clearFilters',
            'closePreviewModal', 'closePermissionsModal', 'updatedUserSearch',
            // Closes the replace-a-policy box; writes nothing.
            'cancelReplacePolicyFile',
            'updatedPermissionFilterType', 'updatedPermissionFilterValue',
            // Fills the second list of "Share with a group"; reads names only, writes nothing.
            'updatedGroupType',
        ],
        'badges.badges-module' => ['openBadgeModal'],
        // Neither contract.contract-create nor contract.contract-edit has any
        // exempt action: the wizard's step navigation and updated* hooks were
        // removed along with the wizard itself, and every action that remains
        // is mapped to a permission above.
        'contract.contract-details' => ['nextPage', 'prevPage', 'setPage'],
        // Dismisses the modal and clears its state. Writes nothing; the two
        // actions that do write are mapped to contracts.create above.
        'contract.contract-renew-modal' => ['close', ...$closeGuard],
        // The work days & hours card (contract page and employee profile). The
        // direct or technical manager may change the days too, and holds no
        // contracts.* permission, so no permission name fits: every action
        // re-runs ContractPolicy::changeWorkDays on the record (HR of the city
        // or Syria with contracts.update, or that manager), and save() goes
        // through ContractWorkPatterns::change()'s own checks. close() writes nothing.
        'contract.contract-work-days' => ['openChange', 'toggleDay', 'updatedDays', 'updatedEffectiveFrom', 'save', 'close', ...$closeGuard],
        // B3: retryLoad re-renders read-only data; placeholder renders the lazy skeleton.
        // Every dashboard tile (prompt 4) is lazy, so each has placeholder
        // (IsDashboardTile: the card skeleton, reads nothing). The cards that were
        // sections of dashboard.index (team, news, upcoming events, pending
        // requests, checklist, badges) read only the caller's own records, or
        // what the dashboard has always shown everyone, exactly as before.
        'dashboard.calendar-card' => ['next', 'prev', 'goToday', 'jumpTo', 'retryLoad', 'placeholder'],
        'dashboard.contract-type-employees-statistics' => ['retryLoad', 'placeholder'],
        'dashboard.department-employee-statistics' => ['retryLoad', 'placeholder'],
        // saveLayout/resetLayout (HasDashboardLayout) are self-scoped: only the caller's
        // own row for the active role, cleaned so a tile the role may not have is dropped.
        // addTile is saveLayout followed by a render (the tile being added was never drawn);
        // applyPreset writes one of DashboardLayout::presets() into that same row.
        'dashboard.index' => ['retryLoad', 'saveLayout', 'resetLayout', 'addTile', 'applyPreset'],
        'dashboard.job-level-employee-statistics' => ['retryLoad', 'placeholder'],
        'dashboard.salary-per-employee-statistics' => ['retryLoad', 'placeholder'],
        'dashboard.upcoming-leaves-card' => ['retryLoad', 'placeholder'],
        'dashboard.no-leaves-employees-statistics' => ['retryLoad', 'placeholder'],
        'dashboard.soon-ending-contracts-card' => ['retryLoad', 'placeholder'],
        'dashboard.my-leaves-card' => ['placeholder'],
        'dashboard.team-card' => ['retryLoad', 'placeholder'],
        'dashboard.news-card' => ['retryLoad', 'placeholder'],
        'dashboard.upcoming-events-card' => ['retryLoad', 'placeholder'],
        'dashboard.pending-requests-card' => ['retryLoad', 'placeholder'],
        'dashboard.checklist-card' => ['retryLoad', 'placeholder'],
        'dashboard.badges-card' => ['retryLoad', 'placeholder'],
        // Prompt 8 tiles, read-only. Who is out and birthdays read TeamCoverage on the
        // team calendar's default scope for the active role; next holiday and leave
        // balance read the caller's own contract only.
        'dashboard.who-is-out-card' => ['retryLoad', 'placeholder'],
        'dashboard.next-holiday-card' => ['retryLoad', 'placeholder'],
        'dashboard.board-meeting-card' => ['retryLoad', 'placeholder'],
        'dashboard.leave-balance-card' => ['retryLoad', 'placeholder'],
        'dashboard.birthdays-card' => ['retryLoad', 'placeholder'],
        // The clock reads only the caller's own active contract (its schedule) and the holidays that reach it.
        'dashboard.clock-card' => ['retryLoad', 'placeholder'],
        // The glance card reads only the caller's own work city (for the weather, WeatherFeed) and the time.
        'dashboard.glance-card' => ['retryLoad', 'placeholder'],
        // The viewer's own record only: their current contract and own leave requests
        // (attention), their own balances (request leave: a GET form to the leave page,
        // which writes nothing), their own employee row (me).
        'dashboard.attention-card' => ['retryLoad', 'placeholder'],
        'dashboard.request-leave-card' => ['retryLoad', 'placeholder'],
        'dashboard.me-card' => ['retryLoad', 'placeholder'],
        // Live versions of pages (Add to dashboard), read-only: my-requests reads the caller's
        // own requests, employees the employees page's own rows (employees.view, inActiveCities),
        // and the two record cards ask EmployeePolicy (viewRecords / viewDirectory) on every render.
        'dashboard.my-requests-card' => ['retryLoad', 'placeholder'],
        'dashboard.employees-card' => ['retryLoad', 'placeholder'],
        'dashboard.employee-contracts-card' => ['retryLoad', 'placeholder'],
        'dashboard.employee-contact-card' => ['retryLoad', 'placeholder'],
        // Every profile section card asks its section's EmployeePolicy ability on each render.
        'dashboard.employee-section-card' => ['retryLoad', 'placeholder'],
        // Reads the statistics.view, city-scoped /employee-statistics endpoint from the browser.
        'dashboard.employee-chart-statistics' => ['placeholder'],
        // One contract statistics card; render() asks DashboardLayout::allowed (statistics.view + the role's cities).
        'dashboard.contract-stats-card' => ['retryLoad', 'placeholder'],
        // One item of a page's card grid (folder, file, program, centre); render() asks DashboardLayout::allowed.
        'dashboard.item-card' => ['retryLoad', 'placeholder'],
        // toggle is self-scoped like saveLayout: only the caller's own row for the active role,
        // and only a card DashboardLayout::allowed() gives them (403 otherwise).
        'dashboard.add-to-dashboard' => ['toggle'],
        // A big shortcut's data: render() asks DashboardLayout::isApp + allowed for the
        // locked tile key, and each figure keeps its page's scope (WorkInbox, Contract::visibleTo()).
        'dashboard.app-card' => ['retryLoad', 'placeholder'],
        // load() reads one group's figures into the component's own state, only for a
        // group HubGroups::for() gives the caller; each figure re-asks its page's permission
        // and scope (contracts.view + visibleTo, positions.view, the request policy). Writes nothing.
        'dashboard.hub' => ['load'],
        // The late band and decision cards read the caller's own WorkInbox::shared
        // snapshot and Contract::visibleTo().
        'dashboard.late-card' => ['retryLoad', 'placeholder'],
        'dashboard.decisions-card' => ['retryLoad', 'placeholder'],
        // skipDraft is pure navigation (a redirect, no data read or write) and
        // updatedDraftCityId/updatedDraftProgramId only reset the draft
        // cascade's own in-memory selections — the same class as
        // setActiveTab, not the mapped createDraftAndContinue/
        // positionOptionsForDraft/programOptionsForDraft/citiesForDraft/
        // canPickAnyDraftCity above.
        // updatedInfoForm: a changed field on the form; saving is what needs employees.create.
        'employee.employee-create' => ['setActiveTab', 'toggleBoardMember', 'skipDraft', 'updatedDraftCityId', 'updatedDraftProgramId', 'updatedInfoForm',
            'mountRemembersReturnTo', // C2 lifecycle hook (Livewire refuses direct calls to mount*): reads ?from through SafeReturn, writes nothing
        ],
        // C3 work inbox: no permission of its own, by design (approval-source-contract.md §5).
        // Each action re-reads the record and runs its domain owner, which authorizes inside
        // its lock: decide -> LeaveRequestForm::submitDecision (Gate decide, LeaveDecisionAuthority),
        // markSeen/object -> LeaveRequestReview (Gate review/object), confirmItem/applyBatch ->
        // ChecklistWorkflow (row scoped to the actor, plus checklists.deliver/receive),
        // finalizeItem -> Gate update on the employee + ChecklistWorkflow::finalizeReturn.
        // previewBatch writes nothing; setFilter changes the view only.
        // C5 team calendar: move/goToday/openDay/jumpTo only change the period shown.
        // What is shown comes from TeamCoverage on every render, scoped to the
        // active role; the URL values are re-checked there.
        'team.calendar' => ['move', 'goToday', 'openDay', 'jumpTo'],
        // approveProfile/rejectProfile (D1): ProfileChangeRequests::canDecide, i.e.
        // HR of the employee's city through EmployeePolicy::update, under a row lock.
        // previewSeenOlderThan writes nothing; applySeenOlderThan (T3) runs each row of
        // WorkInbox::reviewsOlderThan (the S2 query, scoped to the caller) through
        // LeaveRequestReview::markSeen, which authorizes `review` under the row lock.
        // switchRole (T11) calls User::setActiveRole(), which aborts unless the
        // role is already assigned to this user, like auth.role-switcher's switchTo.
        'inbox.index' => ['setFilter', 'decide', 'markSeen', 'object', 'confirmItem', 'finalizeItem', 'previewBatch', 'applyBatch', 'approveProfile', 'rejectProfile', 'previewSeenOlderThan', 'applySeenOlderThan', 'switchRole'],
        // AI assistant: every signed-in user may ask, so there is no permission to
        // check. send() answers only about the caller: EmployeeTools reads the
        // signed-in user's own record and takes no parameters, and each call is
        // counted against the per-user hourly limit. clear() starts a new
        // conversation for the caller.
        // confirmDraft() takes only the id of a draft saved in the caller's own
        // conversation (never the draft itself from the browser), can succeed once
        // per draft (an atomic cache claim), and hands it to the RecordDraft of its
        // type (leave, news, employee, contract...), which re-checks the caller's
        // permission and re-validates it exactly as that record's create screen
        // does. cancelDraft() only marks that draft discarded. placeholder() is the lazy panel's loading markup.
        // openConversation()/deleteConversation() act only on the signed-in user's own
        // saved conversations (AssistantConversation::ownedBy).
        'assistant.chat' => ['send', 'clear', 'confirmDraft', 'cancelDraft', 'placeholder', 'openConversation', 'deleteConversation'],
        // C2 header search: a lifecycle hook (Livewire refuses direct calls to updated*) that only
        // trims the term and counts it against the per-user search limit. Results come from
        // DirectoryAccess::constrain() and the active role's menu on every render.
        // showRecents (prompt 9) only flags the empty box open; the caller's own recents are
        // read and filtered the same way (NavigationMemory) on render.
        // setType only narrows the search to one kind of result (every kind is searched through the
        // scope of the page that lists it, SmartSearch); templatesFor is mapped to message-templates.use.
        'layout.global-search' => ['updatedQ', 'showRecents', 'setType'],
        // The add*/openInitiateReturnModal methods stage rows in the in-memory
        // form object; nothing is written until the mapped save* action runs,
        // and mount() has already authorized 'update' on this employee.
        'employee.employee-edit' => [
            'setActiveTab', 'toggleBoardMember', 'addEducation', 'addCourse',
            'addExperience', 'addRelative', 'addAttachment', 'openInitiateReturnModal',
        ],
        // refreshJourney only re-renders the panel after the edit page saves.
        'employee.onboarding-journey-panel' => ['refreshJourney'],
        // refreshJourneys only re-renders the renewal panel after the edit page saves.
        'employee.renewal-journey-panel' => ['refreshJourneys'],
        // refreshJourney only re-renders the exit panel after the edit page saves.
        'employee.offboarding-journey-panel' => ['refreshJourney'],
        // toggleVacancies only flips whether empty positions are drawn and
        // rebuilds the same tree; vacant positions hold no person's data.
        'position.org-chart' => [
            'zoomIn', 'zoomOut', 'resetZoom', 'fitToScreen', 'expandAll',
            'collapseAll', 'toggleCollapse', 'toggleDensity', 'resetFilters',
            'toggleVacancies',
            // Reports whether the viewer may see the critical tag; writes nothing.
            'canSeeCritical',
        ],
        'position.directory' => ['resetFilters'],
        // Reset the dependent center selection and pass the city through
        // validPositionFormCityId(), which refuses a city outside the
        // caller's scope. Nothing is written until the mapped save() runs.
        'position.position-create' => ['updatedFormCityId'],
        'position.position-edit' => ['updatedFormCityId'],
        'program-management.center.center-details' => ['switchTab'],
        'news.today-events-card' => ['loadEvents', 'placeholder'],

        // --- Route-gated reads ----------------------------------------------
        // Reached only through routes carrying active_permission:statistics.view,
        // and both now apply the caller's city scope to every aggregate.
        'statistics.contract-statistics' => ['loadData', 'resetFilters'],
        'employee.employee-statistics' => ['getStatistics'],
        // D1 profile section editing. Not a single permission: openSection and
        // saveSection check EmployeeProfile::canEditSection() on every call
        // (EmployeePolicy::update for HR in scope, or the active owner for
        // their own record, meeting 19/11; never identity, contract or pay),
        // write only that section's columns, and refuse a stale save.
        // reloadSection re-opens through the same check; the close guard
        // writes nothing. openEntry/saveEntry: the active owner only, for their
        // own record (ProfileChangeRequests::canAdd); written at once and
        // reported to HR of the employee's city (ProfileEditNotifier).
        'employee.employee-profile' => ['openSection', 'saveSection', 'reloadSection', 'openEntry', 'saveEntry', ...$closeGuard],
    ],
];
