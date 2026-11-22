<?php

use App\Mcp\PerfWatchServer;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

// The MCP server for AI assistants (Claude Code, claude.ai connectors). A
// personal token from the Account page, sent as "Authorization: Bearer ...".
// No OAuth discovery is advertised: clients use the fixed header.
Mcp::web('/mcp', PerfWatchServer::class)
    ->middleware(['auth:sanctum', CheckAbilities::class.':mcp:read', 'throttle:mcp'])
    ->name('mcp');
