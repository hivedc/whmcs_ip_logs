<?php

use WHMCS\Database\Capsule;

function ip_logs_config()
{
    return [
        // Display name for your module
        'name' => 'Client IP Logs',
        // Description displayed within the admin interface
        'description' => 'Records client IP address history',
        // Module author name
        'author' => 'Hive Data Center',
        // Default language
        'language' => 'english',
        // Version number
        'version' => '1.1',
        // Variables
        'fields' => [
            'retention_months' => [
                'FriendlyName' => 'Keep IP history (months)',
                'Type' => 'text',
                'Size' => '5',
                'Default' => '12',
                'Description' => 'Login IPs older than this are deleted by the daily cron. 0 keeps everything.',
            ],
        ]
    ];
}

function ip_logs_activate()
{
    // Create custom tables and schema
    try {
        // History survives deactivation, so only create the table the first time.
        if (Capsule::schema()->hasTable('mod_ip_logs')) {
            return ['status' => 'success', 'description' => 'mod_ip_logs already exists; existing IP history kept.'];
        }
        Capsule::schema()
            ->create(
                'mod_ip_logs',
                function ($table) {
                    $table->increments('id');
                    $table->integer('user_id');
                    $table->string('ip', 64);
                    $table->dateTime('login_datetime');
                }
            );
            // Text displayed when activating the module
            return [
                'status' => 'success',
                'description' => 'mod_ip_logs activated.',
            ];
    } catch (\Exception $e) {
        return [
            'status' => "error",
            'description' => 'Unable to create mod_ip_logs: ' . $e->getMessage(),
        ];
    }
}


function ip_logs_deactivate()
{
    // Keep mod_ip_logs: login IP history is evidence (abuse, fraud, access disputes) and
    // must not vanish because the module was switched off. Drop the table by hand if
    // the history really has to go.
    return [
        'status' => 'success',
        'description' => 'Client IP Logs deactivated. Existing IP history (mod_ip_logs) was kept.',
    ];
}
