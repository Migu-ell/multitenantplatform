<?php

declare(strict_types=1);

return [
    // Unfinished or future-dated policy documents also keep the gate inactive.
    'require_terms_acceptance' => env('LEGAL_REQUIRE_TERMS_ACCEPTANCE', true),
];
