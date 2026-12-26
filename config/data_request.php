<?php

return [

    // When true, POST /data-requests/{id}/process start requires an approved
    // core.approval_record row for the data_request business object.
    'require_approval' => (bool) env('DATA_REQUEST_REQUIRE_APPROVAL', false),

];
