<?php
// Copy this file to config.php and put your own database data there.
// config.php is NOT in the repo (.gitignore), because everyone has different passwords.
return [
    'db_host' => '127.0.0.1',
    'db_name' => 'cms',
    'db_user' => 'root',
    'db_pass' => '',
    // Cloudflare Turnstile secret key (free widget, hostnames: localhost, 127.0.0.1).
    // Must match the site key in Assets/js/login.js.
    'turnstile_secret' => '0x4AAAAAAGVPeGO4LZDfdHVrnhtSzkjtwBQ',
    // AI chat assistant. OPTIONAL: with no key the chat uses a free AI that needs no key.
    // A Groq key (free at console.groq.com) gives a faster, better model.
    // Another provider with the same (OpenAI-style) API only needs these three lines changed.
    'ai_url'   => 'https://api.groq.com/openai/v1/chat/completions',
    'ai_model' => 'openai/gpt-oss-120b',
    'ai_key'   => '',   // your key here – never commit it (config.php is in .gitignore)
    // mockgateway test credentials (copy the key into your local config.php)
    'mockgateway_slug' => 'stripe-nto8tj',
    'mockgateway_key' => '',
    'debug'   => true,   // true = show error details; set to false before submission
];
