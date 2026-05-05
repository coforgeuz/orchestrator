<?php

declare(strict_types=1);

use App\Tasks\Trackers\ClickUp\ClickUpTracker;
use App\Tasks\Trackers\Jira\JiraTracker;
use App\Tasks\Trackers\Trello\TrelloTracker;

/*
|--------------------------------------------------------------------------
| Task tracker registry
|--------------------------------------------------------------------------
| The poller resolves the active tracker by name (TRACKER env var) and
| delegates everything to it. Adding a new tracker = implement
| TaskTracker, add an entry here, set TRACKER in .env.
|
| Each `options` array is passed to the driver via container makeWith,
| so it must use named parameters that match the driver's constructor.
*/

return [

    'default' => env('TRACKER', 'jira'),

    'trackers' => [

        'jira' => [
            'driver'  => JiraTracker::class,
            'options' => [
                'baseUrl'     => rtrim((string) env('JIRA_BASE_URL', ''), '/'),
                'email'       => (string) env('JIRA_EMAIL', ''),
                'token'       => (string) env('JIRA_API_TOKEN', ''),
                'accountId'   => (string) env('JIRA_ACCOUNT_ID', ''),
                'projectKey'  => (string) env('JIRA_PROJECT_KEY', ''),
                // Highest-priority first, then oldest within the same priority
                // bucket so creeping low-priority work doesn't starve fresh
                // High/Highest tickets. Override by setting JIRA_JQL.
                'jqlTemplate' => (string) env(
                    'JIRA_JQL',
                    'project = {project} AND status = "To Do" AND assignee = currentUser() ORDER BY priority DESC, created ASC'
                ),
                // Optional inclusive minimum priority. Comma-separated list of
                // Jira priority names that the poller will accept; e.g.
                // "Highest,High,Medium" drops Low/Lowest. Empty = no filter.
                'minPriorities' => array_values(array_filter(array_map(
                    'trim',
                    explode(',', (string) env('JIRA_MIN_PRIORITIES', ''))
                ))),
                'fields' => [
                    'summary',
                    'description',
                    'status',
                    'priority',
                    'issuetype',
                    'assignee',
                    'comment',
                    'statuscategorychangedate',
                    'updated',
                ],
                'maxResults' => (int) env('JIRA_MAX_RESULTS', 50),
                'timeout'    => (int) env('JIRA_HTTP_TIMEOUT', 60),
                // Per-agent Jira identities. Keyed by Role->value. When a
                // role has email+token set, comments authored by that
                // agent are posted as that user; the accountId is used
                // by the assignee endpoint when handing the ticket off.
                // Missing/blank rows fall back to the service account.
                'identities' => [
                    'pm' => [
                        'email'     => (string) env('JIRA_PM_EMAIL', ''),
                        'token'     => (string) env('JIRA_PM_API_TOKEN', ''),
                        'accountId' => (string) env('JIRA_PM_ACCOUNT_ID', ''),
                    ],
                    'backend' => [
                        'email'     => (string) env('JIRA_BACKEND_EMAIL', ''),
                        'token'     => (string) env('JIRA_BACKEND_API_TOKEN', ''),
                        'accountId' => (string) env('JIRA_BACKEND_ACCOUNT_ID', ''),
                    ],
                    'frontend' => [
                        'email'     => (string) env('JIRA_FRONTEND_EMAIL', ''),
                        'token'     => (string) env('JIRA_FRONTEND_API_TOKEN', ''),
                        'accountId' => (string) env('JIRA_FRONTEND_ACCOUNT_ID', ''),
                    ],
                    'qa' => [
                        'email'     => (string) env('JIRA_QA_EMAIL', ''),
                        'token'     => (string) env('JIRA_QA_API_TOKEN', ''),
                        'accountId' => (string) env('JIRA_QA_ACCOUNT_ID', ''),
                    ],
                    'security' => [
                        'email'     => (string) env('JIRA_SECURITY_EMAIL', ''),
                        'token'     => (string) env('JIRA_SECURITY_API_TOKEN', ''),
                        'accountId' => (string) env('JIRA_SECURITY_ACCOUNT_ID', ''),
                    ],
                ],
            ],
        ],

        'trello' => [
            'driver'  => TrelloTracker::class,
            'options' => [
                // 'apiKey' => env('TRELLO_API_KEY'),
                // 'token'  => env('TRELLO_TOKEN'),
                // 'boardId' => env('TRELLO_BOARD_ID'),
            ],
        ],

        'clickup' => [
            'driver'  => ClickUpTracker::class,
            'options' => [
                // 'apiToken' => env('CLICKUP_API_TOKEN'),
                // 'listId'   => env('CLICKUP_LIST_ID'),
            ],
        ],
    ],

    'statuses' => [
        'in_progress' => env('TRACKER_STATUS_IN_PROGRESS', 'In Progress'),
        'review'      => env('TRACKER_STATUS_REVIEW', 'Review'),
    ],
];
