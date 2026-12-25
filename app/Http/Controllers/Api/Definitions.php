<?php

namespace App\Http\Controllers\Api;

use erikwang2013\apidoc\annotation as Apidoc;

/**
 * Shared apidoc definitions referenced via ref from endpoint annotations.
 */
class Definitions
{
    #[Apidoc\Header(name: 'Authorization', type: 'string', require: true, desc: 'Bearer access token')]
    public function bearerHeader(): void {}
}
