<?php

declare(strict_types=1);

namespace McpStat;

enum ErrorCategory: string
{
    case JSONRPC_ERROR = 'jsonrpc_error';
    case TOOL_ERROR = 'tool_error';
    case EXECUTION_ERROR = 'execution_error';
    case HTTP_ERROR = 'http_error';
    case OTHER = 'other';
}
