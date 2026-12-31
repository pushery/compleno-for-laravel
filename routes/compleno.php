<?php

declare(strict_types=1);

// The package defines no routes. It is a middleware, a facade and a Blade directive; there is
// nothing here for a consumer to hit.
//
// The service provider does not call loadRoutesFrom() on this file either, and that pairing is
// deliberate: wiring over an empty file is machinery with no consumer. The two move together, so
// a route added below needs the provider to load the file in the same change — otherwise the
// route is defined and never registered, which reaches a consumer as a 404 with nothing in the
// package to explain it.
