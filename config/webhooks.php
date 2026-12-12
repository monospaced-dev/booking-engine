<?php

return [
    /*
     * Local development only. When true, webhook URLs may use http, any port,
     * and addresses on private networks (localhost, 192.168.x.x, ...), so a
     * consumer running on your own machine can receive deliveries. Never set
     * this in the cluster: it switches off the protection that stops a webhook
     * URL from pointing the engine at your own network.
     */
    'allow_private_urls' => (bool) env('WEBHOOKS_ALLOW_PRIVATE_URLS', false),

    /* Most webhooks one tenant may register. */
    'max_endpoints_per_tenant' => 10,

    /* Seconds the engine waits for a receiver: to connect, then in total. */
    'connect_timeout' => 3,
    'timeout' => 5,

    /*
     * Wait before each retry, in seconds, after attempt 1, 2, ... A delivery
     * gets one more attempt than there are entries here (7 attempts over
     * about 21 hours), then is marked failed.
     */
    'retry_delays' => [60, 300, 1800, 7200, 21600, 43200],

    /* Events, with their deliveries, are deleted after this many days. */
    'retention_days' => 7,
];
