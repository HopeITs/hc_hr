<?php

return [
    // The reason of an annual or unpaid leave, picked from a fixed list (App\Enums\LeaveReason).
    'reasons' => [
        'travel' => 'Travel',
        'family' => 'Family matter',
        'home_repairs' => 'Home repairs',
        'rest' => 'Rest',
        'overtime_compensation' => 'Overtime off',
        'medical_appointment' => 'Doctor visit',
        'official_errand' => 'Paperwork',
        'study_exam' => 'Study or exam',
        'social_occasion' => 'Social occasion',
        'other' => 'Other reason',
        'legend' => 'Reason for the leave',
        'details' => 'Reason details',
        'details-optional' => 'Details (optional)',
        'details-hint-other' => 'Write the reason clearly.',
        'details-hint-soon' => 'This leave starts very soon, so write the reason clearly for whoever decides.',
        'details-hint-optional' => 'You may add a few words. Your manager and HR see them.',
        'choose' => 'Choose the reason for the leave from the list.',
        'details-required' => 'Write the reason details.',
    ],

    // My leaves: the balances nobody has used yet fold away (annual, and any type in use, stay).
    'balances' => [
        'show-others' => '{1} Show the other balance|[2,*] Show the other :count balances',
        'hide-others' => 'Hide the other balances',
        // A 2027 balance with half a day left over: "17½ Days" (LeaveBalance::exactLabel).
        'days-half' => '{0} Half a Day|[1,*] :count Days',
    ],

    // Leave request workflow status: one term per status, used everywhere.
    'cancel' => [
        'action' => 'Cancel this leave',
        'title' => 'Cancel this leave?',
        'message' => 'The request stays in the list as cancelled and its hours go back to the balance.',
        'confirm' => 'Cancel leave',
        'done' => 'Leave cancelled and the balance restored.',
    ],

    'status' => [
        'pending' => 'Pending',
        'overdue' => 'Overdue',
        'awaiting-hr' => 'Awaiting HR',
        'awaiting-hr-long' => 'The manager approved; waiting for HR approval',
        'accepted' => 'Accepted',
        'rejected' => 'Rejected',
        'cancelled' => 'Cancelled',
    ],

    // Unit of a leave request / balance adjustment (radio options, table type column).
    'unit' => [
        'legend' => 'Leave unit',
        'column' => 'Days or hours',
        'day' => 'Day',
        'hour' => 'Hour',
    ],

    // Leave type eligibility labels (App\Enums\LeaveType).
    'gender' => [
        'any' => 'All',
        'male' => 'Male',
        'female' => 'Female',
    ],

    'marital' => [
        'any' => 'All',
        'single' => 'Single',
        'married' => 'Married',
    ],

    'select-employee' => 'Select employee…',

    // Separator between the start and end of a period ("from → to").
    'range-separator' => '→',
    'exceptional-december' => 'Exceptional December leave',

    // Counted durations. Always pass the number as :count.
    'duration' => [
        'days' => '{0} :count days|{1} :count day|[2,*] :count days',
        'days-fraction' => ':count days',
        'hours' => '{0} :count hours|{1} :count hour|[2,*] :count hours',
        'minutes' => '{0} :count minutes|{1} :count minute|[2,*] :count minutes',
        'and' => ':first and :second',
    ],

    'validation' => [
        'start-hour-within-working-hours' => 'The start time must be within the center\'s working hours.',
        'end-hour-within-working-hours' => 'The end time must be within the center\'s working hours.',
        'end-hour-after-start-hour' => 'The end time must be after the start time.',
        'max-hours' => 'The duration must not exceed :max.',
        'max-days' => 'The total leave duration (:days) exceeds the allowed maximum (:max).',
        'range-too-long' => 'A single request can cover at most :days days. Split it into shorter requests.',
        'start-in-past' => 'A leave cannot start on a day that has passed. Choose today or a later date; for past sick leave, ask HR.',
        'end-before-start' => 'The end date is before the start date. Choose an end date on or after the start date.',
        'overlap' => 'You already have a leave request for :period (:status). Change these dates, or edit that request instead.',
    ],

    // Result of sending or updating a request (A3).
    'submit' => [
        'sent' => 'Leave request sent. Status: :status.',
        'updated' => 'Leave request updated. Status: :status.',
        'sent-title' => 'Your leave request was sent',
        'updated-title' => 'Your leave request was updated',
        'view-details' => 'View details',
        'dismiss' => 'Hide this message',
        'in-progress' => 'This request is still being saved. Wait a moment, then check your list before sending it again.',
    ],

    // Who acts next on a request, read from the real approval rules.
    // C3: HR's note on a reviewed or objected request (field label in errors).
    'review' => [
        'notes-title' => 'Notes from HR',
        'kind' => [
            'note' => 'Note',
            'objection' => 'Objection',
        ],
        'note' => 'note',
    ],

    'next-step' => [
        'title' => 'Next step',
        // C3 (DEC-05 revision): only the direct manager decides; HR is informed.
        'pending-managers-and-hr' => 'Waiting for a decision from :managers, who has been sent a notification. The HR team in :city has been informed.',
        'pending-managers' => 'Waiting for a decision from :managers, who has been sent a notification.',
        'pending-managers-hr-reader' => 'Waiting for a decision from :managers, who has been sent a notification. You have been informed.',
        'pending-hr' => 'Waiting for a decision from the HR team in :city, which has been sent a notification.',
        'awaiting-hr-approval' => 'Your manager :manager approved this exceptional December leave. It now waits for the approval of the HR team in :city; nothing is deducted until HR approves.',
        'awaiting-hr-approval-other' => 'The manager :manager approved this exceptional December leave. It now waits for the approval of the HR team in :city.',
        'pending-unassigned' => 'Waiting for a decision from HR. No manager or HR account was found to notify, so please let your HR team know.',
        'managers' => '{1} your manager :names|[2,*] your managers :names',
        // G-C-12: the same request read by someone other than the requester.
        'managers-other' => '{1} the direct manager :names|[2,*] the direct managers :names',
        'managers-female' => '{1} your manager :names|[2,*] your managers :names',
        'managers-other-female' => '{1} the direct manager :names|[2,*] the direct managers :names',
        'notified-male' => '',
        'notified-female' => '',
        'notified-many' => '',
        'pending-you' => 'Waiting for your decision.',
        'or' => ':first or :last',
        'list-separator' => ', ',
        'decided-by' => 'Decided by :name on :date.',
        'decided-on-behalf' => 'Decided by :name (HR) on behalf of :manager on :date.',
        'decided-no-manager' => 'Decided by :name (HR, no direct manager) on :date.',
        'decided-hr-approval' => 'Approved by the manager :manager, then decided by :name (HR) on :date.',
        'decided' => 'Decided on :date.',
        'awaiting-hr' => 'Next: HR marks the decision as seen. Nothing is needed from you.',
        'hr-seen' => 'HR has seen the decision. There are no further steps.',
    ],

    // G-B-1: a decision opened or saved after the request was already decided.
    'decision' => [
        'already' => [
            'accepted-by' => 'This request was already accepted by :name on :date. Your decision was not saved.',
            'rejected-by' => 'This request was already rejected by :name on :date. Your decision was not saved.',
            'accepted' => 'This request was already accepted on :date. Your decision was not saved.',
            'rejected' => 'This request was already rejected on :date. Your decision was not saved.',
            'accepted-by-you' => 'Your decision to accept this request was already saved on :date. Nothing more is needed.',
            'rejected-by-you' => 'Your decision to reject this request was already saved on :date. Nothing more is needed.',
        ],
        // G-C-4: who decided, from the stored basis (HR's review row).
        'summary' => [
            'accepted-manager' => 'The manager :name accepted this request.',
            'rejected-manager' => 'The manager :name rejected this request.',
            'accepted-on-behalf' => 'HR (:name) accepted this request on behalf of :manager.',
            'rejected-on-behalf' => 'HR (:name) rejected this request on behalf of :manager.',
            'accepted-no-manager' => 'HR (:name) accepted this request (no direct manager).',
            'rejected-no-manager' => 'HR (:name) rejected this request (no direct manager).',
            'accepted-hr-approval' => 'The manager (:manager) and HR (:name) approved this exceptional December leave.',
            'rejected-hr-approval' => 'The manager (:manager) approved, then HR (:name) rejected this exceptional December leave.',
            'accepted-by' => ':name accepted this request.',
            'rejected-by' => ':name rejected this request.',
            'accepted' => 'This request was accepted.',
            'rejected' => 'This request was rejected.',
        ],
    ],

    // A5-M: the leave request dialog (new and edit). The close guard's wording is general.unsaved.*.
    'modal' => [
        'new-title' => 'Request leave',
        'submit' => 'Submit leave request',
        'edit-title' => 'Edit leave request',
        'save-changes' => 'Save changes',
    ],

    'eligibility' => [
        'annual-notice-submitted' => 'You cannot submit an annual leave request on or after the termination notice date.',
        'annual-notice-period' => 'Annual leave cannot extend past the termination notice date.',
        'no-balance' => 'There is no balance left for this leave type.',
        'annual-remains' => 'You cannot request unpaid leave while you still have annual leave balance.',
        'annual-exhausted' => 'Your annual leave balance is used up; you can now request unpaid leave.',
        'full-sick-remains' => 'Half-paid sick leave is available only after the fully paid sick leave balance is used up.',
        'already-married' => 'Marriage leave is available only to unmarried employees.',
        'not-married-male' => 'Paternity leave is available only to married male employees.',
        'not-married-female' => 'Maternity leave is available only to married female employees.',
        'first-maternity-not-taken' => 'Second-child maternity leave becomes available once first-child maternity leave has been approved.',
        'maternity-taken' => 'This maternity leave has already been taken.',
    ],

    // The guided request form (category → subtype → dates → summary → details).
    'request' => [
        'steps' => [
            'category' => 'What kind of leave?',
            'subtype' => 'Which one?',
            'unit' => 'By the day or by the hour?',
            'dates' => 'When?',
            'summary' => 'Summary',
            'details' => 'Reason and cover',
        ],
        'step-of' => 'Step :number',
        'done' => 'done',
        'category' => [
            'annual' => 'Annual',
            'sick' => 'Sick',
            'bereavement' => 'Bereavement',
            'marriage' => 'Marriage',
            'paternity' => 'Paternity',
            'maternity' => 'Maternity',
            'unpaid' => 'Unpaid',
        ],
        'subtype' => [
            'daily' => 'Daily',
            'daily-hint' => 'One or more whole days',
            'hourly' => 'Hourly',
            'hourly-hint' => 'A few hours within one day',
            'full-paid' => 'Fully paid',
            'half-paid' => 'Half paid',
            'first-degree' => 'First degree',
            'second-degree' => 'Second degree',
            'first-child' => 'First child',
            'second-child' => 'Second child',
        ],
        'left' => ':amount left',
        'unavailable' => 'Not available yet',
        'none-available' => 'There is no leave you can request right now.',
        'pick-employee-first' => 'Choose the employee first to see their leave types.',
        'none-for-employee' => 'This employee has no leave that can be requested right now.',
        'own-balance' => 'The leave type of this request',
        'duration' => 'Duration',
        'duration-pending' => 'Fill in the dates to see the duration.',
        'period' => 'Period',
        'balance' => 'Balance',
        'balance-after' => ':after left of :available after this request',
        'time-range' => ':date, :from to :to',
    ],

    // The balance behind a request, shown to whoever decides it.
    'decision_balance' => [
        'title' => 'Leave balance of this type',
        'available' => 'Available now',
        'requested' => 'This request',
        'pending_others' => 'Other pending requests',
        'after' => 'Left if accepted',
        'short' => 'Short by :amount',
    ],

    // The alternative employee (meeting 19/11): only colleagues free for the
    // whole period are listed, and the decider may name another one.
    'alternative' => [
        'available-hint' => 'Only colleagues who are not on leave or off during this period are listed.',
        'decision-label' => 'Alternative employee',
        'decision-hint' => 'You may name another colleague who is free for the whole period. The requester and the alternative are told.',
        'current-unavailable' => 'The alternative named in the request is on leave or off during this period.',
        'none' => 'No alternative',
    ],

    'alternative-changed' => [
        'title' => 'Alternative employee changed',
        'body' => 'Your :type leave was approved with another alternative employee: :current (instead of :previous).',
        'none' => 'none',
    ],

    // What the alternative employee is told: on approval, and when the leave is edited, cancelled or sent back.
    'alternative-notice' => [
        'assigned' => [
            'title' => 'You are the alternative employee',
            'body' => ':name\'s leave :period was approved, and you are their alternative employee.',
        ],
        'moved' => [
            'title' => 'The leave you cover has moved',
            'body' => ':name\'s leave, which you cover, is now :period.',
        ],
        'released' => [
            'title' => 'You are no longer the alternative employee',
            'cancelled' => ':name\'s leave :period was cancelled, so you no longer need to cover it.',
            'reopened' => ':name\'s leave :period was sent back to the manager for a new decision, so you do not need to cover it for now. You will be told if it is approved with you as the alternative.',
            'replaced' => 'Another colleague was named as the alternative for :name\'s leave :period, so you no longer need to cover it.',
        ],
        'period' => [
            'day' => 'on :date',
            'days' => 'from :from to :to',
            'hours' => 'on :date from :from to :to',
        ],
    ],

    // The requester is the named alternative of a colleague away on the same dates (ManagerAbsence::coverDuties).
    'cover-duty' => [
        'badge' => 'Alternative',
        'title' => 'This person is covering for a colleague on these dates',
        'line' => 'Named alternative of :name (leave :status, :from to :to)',
        'advisory' => 'For your information: the request is not blocked. Decide whether someone else should cover.',
        'notice' => 'Note: they are the named alternative of :names on these dates.',
    ],

    // The line under the 2027 annual-leave preview (App\Support\Leave\EntitlementNote).
    'entitlement-note' => [
        'service' => '{1} :count month of service|[0,*] :count months of service',
        'no-service' => 'No earlier service',
        'line' => ':service, :tiers',
        'tier' => '{1} tier :count day|[0,*] tier :count days',
        'until' => ' until :month',
        'then' => ', then :days',
        'carried' => '; includes :days days carried over from the previous contract',
        'months' => [
            1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June',
            7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December',
        ],
    ],

];
