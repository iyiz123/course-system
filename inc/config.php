<?php
return [
    'node'         => 'app01',      // app02 改 app02，app03 改 app03
    'cache_enable' => true,         // 基线压测置 false
    'read_split'   => true,         // 基线压测置 false

    'redis' => [
        'host' => '192.168.200.35',
        'port' => 6379,
        'pass' => 'Redis@Course2026',
    ],
    'db_master' => [
        'host' => '192.168.200.41', 'port' => 3306, 'name' => 'course_db',
        'user' => 'app', 'pass' => 'App@Course2026',
    ],
    'db_slave' => [
        'host' => '192.168.200.42', 'port' => 3306, 'name' => 'course_db',
        'user' => 'app', 'pass' => 'App@Course2026',
    ],
];
