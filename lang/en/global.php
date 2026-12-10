<?php

return [
    'module_title' => 'Cloudflare',
    'page_placeholder' => 'aCloudflare is installed. Its settings page arrives in a later release.',
    'denied' => 'You do not have permission to use aCloudflare.',

    'permissions_group' => 'aCloudflare',
    'permission_use' => 'Use aCloudflare',
    'permission_manage' => 'Manage aCloudflare',

    'queue_worker_title' => 'aCloudflare',
    'queue_worker_description' => 'Cloudflare purge retries and long jobs (rule sync, settings doctor).',
    'queue_hint_system' => 'Jobs run in the CMS task worker. Keep it running:',
    'queue_hint_stask' => 'Jobs run as an sTask worker. Keep it running:',
    'queue_hint_cron' => 'The scheduler needs this cron line:',
    'queue_stask_missing' => 'The queue driver is set to sTask, but sTask is not installed.',
    'job_unknown' => 'Unknown aCloudflare job ":job".',

    'token_invalid_format' => 'The Cloudflare API token is empty or contains spaces.',
    'token_file_missing' => 'No token file is configured. Set token.file in core/custom/config/cms/settings/aCloudflare.php to a path outside the web root, or put CLOUDFLARE_API_TOKEN in core/custom/.env.',
    'token_file_public' => 'The token file must be outside the web root.',
    'token_write_failed' => 'The token file could not be written.',
];
