<?php

declare(strict_types=1);

return [
    // Publish only verified, customer-safe changes. Dates use Asia/Manila.
    'releases' => [
        [
            'id' => '2026-12-user-access-scopes',
            'date' => '2026-12-14',
            'environments' => ['staging', 'production'],
            'title' => 'Clearer staff invitations and access',
            'changes' => [
                ['type' => 'Fixed', 'text' => 'Admin and Operator invitations and role assignments use explicit operator or site coverage and offer roles the sender can grant.'],
                ['type' => 'Improved', 'text' => 'Operator Access Administrator provides staff and station administration without bundled finance or charging-review authority. Operator onboarding remains available to authorized platform administrators.'],
            ],
        ],
        [
            'id' => '2026-12-receipt-timezone',
            'date' => '2026-12-14',
            'environments' => ['staging', 'production'],
            'title' => 'Charging receipt times in Philippine time',
            'changes' => [
                ['type' => 'Fixed', 'text' => 'Charging receipt delivery dates and next-retry details display Philippine time (GMT+8) with clear labels.'],
            ],
        ],
        [
            'id' => '2026-12-guided-kyc-production-testing',
            'date' => '2026-12-14',
            'environments' => ['staging', 'production'],
            'title' => 'Guided identity setup for manual review',
            'changes' => [
                ['type' => 'Improved', 'text' => 'Updated mobile builds support a three-step identity setup, five-position face check and clearer camera guidance. Production testing requires an explicit configuration and human review.'],
            ],
        ],
        [
            'id' => '2026-12-guided-kyc-staging',
            'date' => '2026-12-12',
            'environments' => ['staging'],
            'title' => 'Guided identity check for testing',
            'changes' => [
                ['type' => 'Improved', 'text' => 'Staging testers can try a three-step identity setup, a shorter guided face check, clearer positioning tips and camera assistance. Manual review remains required.'],
            ],
        ],
        [
            'id' => '2026-12-receipt-idle-breakdown',
            'date' => '2026-12-10',
            'environments' => ['staging', 'production'],
            'title' => 'Clearer charging receipts',
            'changes' => [
                ['type' => 'Improved', 'text' => 'New settled-session receipts separate charging cost, the free grace period, billable idle time, idle fees, platform fees and total paid in the email and attached PDF.'],
            ],
        ],
        [
            'id' => '2026-11-changelog',
            'date' => '2026-11-27',
            'environments' => ['staging', 'production'],
            'title' => 'A clearer view of platform updates',
            'changes' => [
                ['type' => 'Added', 'text' => 'A changelog with dated updates for this environment, accessible from the website footer and the admin and operator sidebars.'],
            ],
        ],
        [
            'id' => '2026-11-support-alerts',
            'date' => '2026-11-27',
            'environments' => ['staging'],
            'title' => 'Email alerts for Level 3 support',
            'changes' => [
                ['type' => 'Added', 'text' => 'Escalating a ticket to Level 3 queues an email for eligible, verified Superadmin accounts. The email links to the protected support inbox.'],
                ['type' => 'Improved', 'text' => 'Repeated escalation at the same level does not create another alert.'],
            ],
        ],
        [
            'id' => '2026-11-support-permissions',
            'date' => '2026-11-26',
            'environments' => ['staging', 'production'],
            'title' => 'Support ticket controls for administrators',
            'changes' => [
                ['type' => 'Fixed', 'text' => 'Admin and Superadmin roles can update tickets, reply in the conversation and escalate to Level 3 within their authorized scope.'],
            ],
        ],
    ],
];
