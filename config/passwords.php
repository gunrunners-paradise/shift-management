<?php

return [
    // Apply only when choosing a new password. Login and current-password
    // verification retain their legacy limits so existing accounts keep access.
    'min_length' => 8,
    'max_length' => 20,

    // Wrong current-password checks share one fixed window across the account's
    // sessions and IP addresses. The first failure starts the window.
    'change_max_attempts' => 5,
    'change_decay_seconds' => 15 * 60,
];
