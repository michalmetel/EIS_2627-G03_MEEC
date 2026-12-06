<?php
// Config used ONLY inside Docker. docker-compose.yml mounts it over Project/config/config.php
// in the container, so your own config.php (XAMPP) is never touched.
return [
    'db_host' => 'db',          // the MySQL container's name, not 127.0.0.1
    'db_name' => 'cms',
    'db_user' => 'root',
    'db_pass' => 'root',
    // Same Turnstile secret as config.example.php (hostnames: localhost, 127.0.0.1).
    'turnstile_secret' => '0x4AAAAAAGVPeGO4LZDfdHVrnhtSzkjtwBQ',
    // AI chat assistant: the key comes from the .env file next to docker-compose.yml
    // (GROQ_API_KEY=...), which is in .gitignore, so it never ends up in git.
    'ai_url'   => 'https://api.groq.com/openai/v1/chat/completions',
    'ai_model' => getenv('GROQ_MODEL') ?: 'openai/gpt-oss-120b',
    'ai_key'   => getenv('GROQ_API_KEY') ?: '',
    // mockgateway test credentials from the local .env file
    'mockgateway_slug' => getenv('MOCKGATEWAY_SLUG') ?: 'stripe-nto8tj',
    'mockgateway_key' => getenv('MOCKGATEWAY_KEY') ?: '',
    'debug'   => true,
];
