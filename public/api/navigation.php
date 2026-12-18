<?php

return [
    'dashboard_icon' => 'bi-grid-1x2 text-lg!',
    'menu_groups' => [
        [
            'label' => 'Candidates', 'icon' => 'bi-people', 'roles' => [100001, 100002],
            'items' => [
                ['label' => 'Overview', 'dashboard' => true, 'route' => 'candidateDashboard', 'icon' => 'bi-speedometer2'],
                ['label' => 'Candidate Engagement', 'route' => 'candidateEngagement', 'icon' => 'bi-person-lines-fill'],
                ['label' => 'Application Collection', 'route' => 'applicantList', 'icon' => 'bi-person-vcard'],
                ['label' => 'Screening Questions Set Mapping', 'route' => 'setupScreeningQuestionsSetMapping', 'icon' => 'bi-ui-checks', 'roles' => [100002]],
            ],
        ],
        [
            'label' => 'Job Requisition', 'icon' => 'bi-file-earmark-text', 'roles' => [100001, 100002],
            'items' => [
                ['label' => 'Overview', 'dashboard' => true, 'route' => 'jobRequisitionDashboard', 'icon' => 'bi-speedometer2'],
                ['label' => 'Requisition', 'route' => 'jobRequisition', 'icon' => 'bi-card-list'],
                ['label' => 'Job Titles', 'route' => 'setupJobTitlesAndPositionMaster', 'icon' => 'bi-card-heading', 'roles' => [100001, 100002]],
                ['label' => 'Job Position Track & Levels', 'route' => 'setupPositionAndLevels', 'icon' => 'bi-diagram-3', 'roles' => [100002], 'section' => 'Settings'],
                ['label' => 'Approval Routing (Requisition)', 'route' => 'setupApprovalRouting', 'icon' => 'bi-signpost-split', 'roles' => [100002], 'section' => 'Settings'],
                ['label' => 'Approval Routing (Offer)', 'route' => 'setupApprovalRouting2', 'icon' => 'bi-signpost-split', 'roles' => [100002], 'section' => 'Settings'],
                ['label' => 'Onboarding Checklist', 'route' => 'setupOnboardingChecklist', 'icon' => 'bi-list-check', 'roles' => [100002], 'section' => 'Settings'],
            ],
        ],
        [
            'label' => 'Interview & Assessment', 'icon' => 'bi-calendar2-check', 'roles' => [100001, 100002, 100003],
            'items' => [
                ['label' => 'Overview', 'dashboard' => true, 'route' => 'interviewDashboard', 'icon' => 'bi-speedometer2', 'roles' => [100001, 100002]],
                ['label' => 'My Interviews', 'route' => 'myInterviews', 'icon' => 'bi-calendar-check', 'roles' => [100001, 100002, 100003]],
                ['label' => 'Approvals', 'route' => 'myApprovals', 'icon' => 'bi-clipboard-check', 'roles' => [100001, 100002]],
                ['label' => 'Candidates', 'route' => 'myCandidates', 'icon' => 'bi-people', 'roles' => [100001, 100002]],
                ['label' => 'Calendar', 'route' => 'myCalendar', 'icon' => 'bi-calendar3', 'roles' => [100001, 100002]],
                ['label' => 'Messages', 'route' => 'myMessages', 'icon' => 'bi-chat-dots', 'roles' => [100001, 100002]],
                ['label' => 'Policies', 'route' => 'myPolicies', 'icon' => 'bi-journal-text', 'roles' => [100001, 100002]],
                ['label' => 'Interview Scheduling & Coordination', 'route' => 'interviewSchedulingAndCoordination', 'icon' => 'bi-calendar2-plus', 'roles' => [100001, 100002]],
                ['label' => 'Interview Outcome & Stage Transition', 'route' => 'interviewOutcomeAndStageTransition', 'icon' => 'bi-arrow-left-right', 'roles' => [100001, 100002]],
                ['label' => 'Interview Templates', 'route' => 'interviewTracksTemplates', 'icon' => 'bi-file-earmark-text', 'roles' => [100002], 'section' => 'Settings'],
                ['label' => 'Assessment Tools & Forms', 'route' => 'assessmentToolsAndForms', 'icon' => 'bi-ui-checks', 'roles' => [100002], 'section' => 'Settings'],
                ['label' => 'Interview Stages & Scorecards', 'route' => 'interviewStages', 'icon' => 'bi-list-check', 'roles' => [100002], 'section' => 'Settings'],
                ['label' => 'Tracks Scooping', 'route' => 'setupInterviewtracksAndtemplates', 'icon' => 'bi-diagram-3', 'roles' => [100002], 'section' => 'Settings'],
                ['label' => 'Collateral Library & Composer', 'route' => 'setupCollateralLibraryComposer', 'icon' => 'bi-collection', 'roles' => [100002]],
            ],
        ],
        [
            'label' => 'Job Posting & Sourcing', 'icon' => 'bi-megaphone', 'roles' => [100001, 100002],
            'items' => [
                ['label' => 'Pending', 'route' => 'forPosting', 'icon' => 'bi-hourglass-split'],
                ['label' => 'Draft', 'route' => 'draftPosting', 'icon' => 'bi-file-earmark'],
                ['label' => 'Posted', 'route' => 'postedPosting', 'icon' => 'bi-check2-square'],
                ['label' => 'Sourcing Tracker', 'route' => 'sourcingTracker', 'icon' => 'bi-graph-up-arrow'],
            ],
        ],
        [
            'label' => 'Final Selection & Offer', 'icon' => 'bi-person-check', 'roles' => [100001, 100002, 100004],
            'items' => [
                ['label' => 'Offer Package Builder', 'route' => 'finalselectionofferofferPackageBulider', 'icon' => 'bi-file-earmark-text', 'roles' => [100001, 100002]],
                ['label' => 'Approval', 'route' => 'finalselectionofferaApproval', 'icon' => 'bi-clipboard-check', 'roles' => [100001, 100002]],
                ['label' => 'Log & Outcome', 'route' => 'finalselectionofferLogAndOutcome', 'icon' => 'bi-journal-check', 'roles' => [100001, 100002]],
                ['label' => 'Pre-Onboarding', 'route' => 'finalselectionofferhandOver', 'icon' => 'bi-person-check'],
            ],
        ],
        [
            'label' => 'Handover to Onboarding', 'icon' => 'bi-person-workspace', 'roles' => [100001, 100002, 100004],
            'items' => [
                ['label' => 'Overview', 'dashboard' => true, 'route' => 'handoverDashaboard', 'icon' => 'bi-speedometer2', 'roles' => [100001, 100002]],
                ['label' => 'Document Collection', 'route' => 'handoverDocumentCollection', 'icon' => 'bi-folder2-open', 'roles' => [100001, 100002]],
                ['label' => 'Start Date & Orientation', 'route' => 'handoverstartDateAndOrientation', 'icon' => 'bi-calendar-event', 'roles' => [100001, 100002]],
                ['label' => 'Employee Profile Sync (Payfactor)', 'route' => 'handoverEmployeeProfileSync', 'icon' => 'bi-arrow-repeat'],
                ['label' => 'Tasks & Reminders (Internal)', 'route' => 'handoverTasksReminders', 'icon' => 'bi-bell', 'roles' => [100001, 100002]],
            ],
        ],
        [
            'label' => 'Document Templates', 'icon' => 'bi-puzzle', 'roles' => [100002],
            'items' => [
                ['label' => 'Welcome Pack', 'route' => 'documentsList?mode=WLCMPCK', 'icon' => 'bi-file-earmark-person'],
                ['label' => 'Counter Offer', 'route' => 'documentsList?mode=CNTOFFR', 'icon' => 'bi-file-earmark-text'],
                ['label' => 'Job Posting', 'route' => 'documentsList?mode=JBPSTNG', 'icon' => 'bi-megaphone'],
            ],
        ],
        [
            'label' => 'Settings', 'icon' => 'bi-gear', 'roles' => [100001, 999999],
            'items' => [
                ['label' => 'Employment Types', 'route' => 'setuEmploymentTypes', 'icon' => 'bi-briefcase', 'roles' => [100001]],
                ['label' => 'Work Mode', 'route' => 'setupWorkmode', 'icon' => 'bi-building', 'roles' => [100001]],
                ['label' => 'Locations', 'route' => 'setupLocations', 'icon' => 'bi-geo-alt', 'roles' => [100001]],
                ['label' => 'Cost Centers', 'route' => 'setupCostCenters', 'icon' => 'bi-cash-stack', 'roles' => [100001]],
                ['label' => 'Departments & Cost Centers', 'route' => 'setupDepartmentAndCostCenter', 'icon' => 'bi-diagram-2', 'roles' => [100001]],
                ['label' => 'Band Reference', 'route' => 'setupBandReference', 'icon' => 'bi-bar-chart-steps', 'roles' => [100001]],
                ['label' => 'Posting Channels (External)', 'route' => 'setupPostingChannelsList', 'icon' => 'bi-broadcast', 'roles' => [100001]],
                ['label' => 'Screening Questions', 'route' => 'setupScreeningQuestionsSetMapping', 'icon' => 'bi-ui-checks', 'roles' => [100001]],
                ['label' => 'Interview Stages & Scorecards', 'route' => 'interviewStages', 'icon' => 'bi-list-check', 'roles' => [100001]],
                ['label' => 'Assessment Tools & Forms', 'route' => 'assessmentToolsAndForms', 'icon' => 'bi-ui-checks', 'roles' => [100001]],
                ['label' => 'Interview Templates', 'route' => 'interviewTracksTemplates', 'icon' => 'bi-file-earmark-text', 'roles' => [100001]],
                ['label' => 'Tracks Scooping', 'route' => 'setupInterviewtracksAndtemplates', 'icon' => 'bi-diagram-3', 'roles' => [100001]],
                ['label' => 'Collateral Library & Composer', 'route' => 'setupCollateralLibraryComposer', 'icon' => 'bi-collection', 'roles' => [100001]],
                ['label' => 'Welcome Pack', 'route' => 'documentsList?mode=WLCMPCK', 'icon' => 'bi-file-earmark-person', 'roles' => [100001]],
                ['label' => 'Counter Offer', 'route' => 'documentsList?mode=CNTOFFR', 'icon' => 'bi-file-earmark-text', 'roles' => [100001]],
                ['label' => 'Job Posting Template', 'route' => 'documentsList?mode=JBPSTNG', 'icon' => 'bi-megaphone', 'roles' => [100001]],
                ['label' => 'User Roles', 'route' => 'setupJobUserRoles', 'icon' => 'bi-person-gear', 'roles' => [999999]],
            ],
        ],
    ],
];
