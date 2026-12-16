<?php

namespace App\Oidc;

use RuntimeException;

/**
 * A verified identity that this install will not sign in. The message is translated and is shown
 * on the login page, because the person reading it has to know what to ask the install owner for.
 */
final class SignInRefused extends RuntimeException {}
