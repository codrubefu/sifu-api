<?php

return [
    'settings' => [
        1 => [
            'delete_user' => [
          //      'service_user' => false,
            ],
            'delete_service' => [
            //    'service_user' => false,
            ],
        ],
    ],

    'disabled_right_groups' => [
       // 1 => ['events', 'event_participants'],
    ],

    'right_groups' => [
        // Keys are the modules ("zones") that can be disabled per organization
        // (php artisan organization:modules:set). Values are right-name patterns.
        'users' => ['users.*'],
        'user-documents' => ['user-documents.*'],
        'groups' => ['groups.*'],
        'rights' => ['rights.*'],
        'locations' => ['locations.*'],
        'services' => ['services.*', 'sms.view'],
        'articles' => ['articles.*'],
        'events' => ['events.*', 'event_participants.*'],
        'payments' => ['payments.*'],
        'custom-fields' => ['custom-fields.*'],
        'grades' => ['grades.*'],
        'campaigns' => ['campaigns.*'],
        'checkins' => ['checkins.*'],
        'dashboard' => ['dashboard.*'],
        'reports' => ['reports.*'],
        'segments' => ['segments.*'],
        'gdpr' => ['gdpr.*'],
        'smtp-settings' => ['smtp_settings.*'],
        'email-templates' => ['email_templates.*'],
    ],
];
