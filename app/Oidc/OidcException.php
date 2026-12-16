<?php

namespace App\Oidc;

use RuntimeException;

/**
 * The provider, its answer, or its token could not be trusted.
 *
 * The message is for the server log and names what failed. It never reaches the page, which shows
 * one translated sentence instead, so a probing request learns nothing about which check refused it.
 */
final class OidcException extends RuntimeException {}
