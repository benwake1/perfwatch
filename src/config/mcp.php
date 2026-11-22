<?php

// Merged over laravel/mcp's own config, so only the keys PerfWatch changes are here.
return [

    // Browser origins allowed to call /mcp besides APP_URL. Hosted Claude
    // connectors may send claude.ai's origin; a personal token is still required.
    'allowed_origins' => ['https://claude.ai', 'https://claude.com'],

];
