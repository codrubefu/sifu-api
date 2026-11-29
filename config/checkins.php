<?php

return [
    // How many previous occurrences of the same event feed the attendance roster.
    'roster_recent_occurrences' => (int) env('CHECKINS_ROSTER_RECENT_OCCURRENCES', 8),
];
