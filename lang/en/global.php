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

    'purge_no_token' => 'No Cloudflare API token is configured, so nothing was purged.',
    'purge_no_zone' => 'No Cloudflare zone is mapped for: :hosts. Those URLs were not purged.',
    'purge_local_urls' => 'Skipped :count purge URL(s) on a local host (e.g. :url): set purge.site_url or pass a host.',
    'purge_local_site_url' => 'aCloudflare builds purge URLs on :url in this console process. Set purge.site_url in core/custom/config/cms/settings/aCloudflare.php so purges reach the real site.',
    'purge_escalated' => 'Purge of :count URL(s) in zone :zone escalated to Purge Everything: :why.',
    'purge_escalated_note' => 'Escalated to Purge Everything: :why',
    'purge_why_rate_limited' => 'Cloudflare rate limit reached',
    'purge_why_too_many' => ':count URLs need more than the allowed batches of :size',
    'purge_gave_up' => 'Gave up after :attempts attempt(s): :error',
    'purge_queue_failed' => 'A purge could not be queued for later: :error',

    'listener_failed' => 'aCloudflare could not work out what to purge (:method): :error',

    'cli_purge_usage' => 'Give exactly one of --url=..., --doc=ID or --all.',
    'cli_doc_no_url' => 'No URL could be built for document :id.',
    'cli_nothing_purged' => 'Nothing was purged: no URL maps to a Cloudflare zone (see the event log).',
    'cli_no_token' => 'not configured',
    'cli_check_not_cached' => 'not run recently (use --check)',
    'cli_no_purges' => 'No purges yet.',
    'cli_ips_updated' => 'Saved :v4 IPv4 and :v6 IPv6 Cloudflare ranges to :file.',
    'cli_ips_failed' => 'Cloudflare IP ranges were not refreshed: :error. The previous list stays in use.',
];
