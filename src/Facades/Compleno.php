<?php

declare(strict_types=1);

namespace Compleno\Facades;

use Compleno\ComplenoManager;
use Compleno\ConsentState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;

/**
 * @method static ConsentState for(Request $request)
 * @method static bool granted(string $category)
 *
 * @see ComplenoManager
 */
final class Compleno extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return ComplenoManager::class;
    }
}
