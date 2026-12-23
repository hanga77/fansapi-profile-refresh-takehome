<?php

namespace App\Upstream;

use App\Models\Profile;

interface UpstreamClient
{
    /** One call to the upstream. Never throws for HTTP or network errors. */
    public function fetch(Profile $profile): UpstreamResponse;
}
