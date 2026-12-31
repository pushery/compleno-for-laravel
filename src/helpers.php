<?php

declare(strict_types=1);

use Compleno\ComplenoManager;
use Illuminate\Container\Container;

if (! function_exists('compleno')) {
    /**
     * Resolve the Compleno manager for server-side consent checks, e.g.
     * `compleno()->for($request)->granted('statistics')`.
     *
     * Resolved through the container rather than through `app()`: that helper is
     * defined only in laravel/framework's Foundation helpers, and this package
     * declares slim illuminate/* components instead, so `app()` would be an
     * undefined function on an installation without the full framework.
     */
    function compleno(): ComplenoManager
    {
        return Container::getInstance()->make(ComplenoManager::class);
    }
}
