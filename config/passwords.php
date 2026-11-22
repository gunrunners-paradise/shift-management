<?php

return [
    // Apply only when choosing a new password. Login and current-password
    // verification retain their legacy limits so existing accounts keep access.
    'min_length' => 8,
    'max_length' => 20,
];
