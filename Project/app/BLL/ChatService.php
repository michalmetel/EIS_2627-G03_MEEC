<?php
// BLL: the AI chat assistant (bottom-right widget on the Home and Client pages).
// The browser only talks to api/chat.php; the API key stays here on the server.
//
// Order questions are answered with OUR data, not the AI's guesses: if the message
// mentions an order number, the tracker result (PublicService::track, same privacy
// rules as the home page) is added to the prompt.
//
// Which AI answers: Groq if a key is set in config.php (faster, better model);
// otherwise, or if Groq fails, a free public AI that needs no key (Pollinations),
// so the chat works for everyone right after a git pull. If both fail, a
// scripted answer is given instead.
class ChatService
{
    const MAX_MESSAGE   = 500;  // characters per message
    const MAX_HISTORY   = 10;   // earlier messages sent back to the AI
    const MAX_PER_HOUR  = 30;   // messages per session per hour (protects the free quota)
    const TIMEOUT       = 20;   // seconds

    // Free OpenAI-style API, no key or sign-up needed (https://pollinations.ai)
    const FREE_URL   = 'https://text.pollinations.ai/openai';
    const FREE_MODEL = 'openai';

    public static function reply(array $messages, ?int $userId): string
    {
        $messages = self::clean($messages);
        if (!$messages || end($messages)['role'] !== 'user') {
            Response::error('Write a message first', 422);
        }
        self::rateLimit();

        $question = end($messages)['content'];
        $orderInfo = self::orderInfo($question, $userId);

        $config = require __DIR__ . '/../../config/config.php';
        $system = self::systemPrompt($userId !== null, $orderInfo);
        $messages = array_merge([['role' => 'system', 'content' => $system]], $messages);

        $answer = null;
        if (!empty($config['ai_key'])) {
            $answer = self::callAi(
                $config['ai_url'] ?? 'https://api.groq.com/openai/v1/chat/completions',
                $config['ai_model'] ?? 'openai/gpt-oss-120b',
                $config['ai_key'],
                $messages,
                // gpt-oss "thinks" before answering: keep that short so the reply fits
                ['reasoning_effort' => 'low']
            );
        }
        $answer ??= self::callAi(self::FREE_URL, self::FREE_MODEL, null, $messages);
        return $answer ?? self::scripted($question, $orderInfo);
    }

    // Keep only {role: user|assistant, content: text}, cut long texts, keep the last messages.
    private static function clean(array $messages): array
    {
        $out = [];
        foreach ($messages as $m) {
            if (!is_array($m) || !in_array($m['role'] ?? '', ['user', 'assistant'], true)) {
                continue;
            }
            $text = trim((string) ($m['content'] ?? ''));
            if ($text === '') {
                continue;
            }
            $out[] = ['role' => $m['role'], 'content' => mb_substr($text, 0, self::MAX_MESSAGE)];
        }
        return array_slice($out, -self::MAX_HISTORY);
    }

    private static function rateLimit(): void
    {
        $now = time();
        $recent = array_filter($_SESSION['chat_times'] ?? [], fn($t) => $t > $now - 3600);
        if (count($recent) >= self::MAX_PER_HOUR) {
            Response::error('You sent a lot of messages. Please try again later.', 429);
        }
        $recent[] = $now;
        $_SESSION['chat_times'] = array_values($recent);
    }

    // "#4", "order 4", "encomenda 4" -> the public tracker result for that order.
    private static function orderInfo(string $text, ?int $userId): ?string
    {
        if (!preg_match('/(?:#|order\s*(?:number|no\.?|n\.?º?)?\s*#?|encomenda\s*#?)(\d{1,10})\b/i', $text, $m)) {
            return null;
        }
        $order = PublicService::track((int) $m[1], $userId);
        if ($order === null) {
            return 'Order #' . $m[1] . ' does not exist in the system.';
        }
        $info = 'Order #' . $order['order_id'] . ' status: ' . $order['status'] . '.';
        $info .= $order['is_owner']
            ? ' This order belongs to the user, who can see it on the map at order.html?id=' . $order['order_id'] . '.'
            : ' Only the status can be shared; for more details the owner must log in.';
        return $info;
    }

    private static function systemPrompt(bool $loggedIn, ?string $orderInfo): string
    {
        $rates = PricingRepository::get();
        $prompt = 'You are the help assistant of CMS, a courier company in Porto, Portugal. '
            . "Answer briefly (at most 4 sentences), in the user's language, in plain text without markdown. "
            . 'Only help with CMS topics; politely refuse anything else. Never invent order data, prices or people.' . "\n\n"
            . "Facts about CMS:\n"
            . '- Price = ' . $rates['fee_base'] . ' EUR base fee + ' . $rates['rate_km'] . ' EUR per km (road distance) + '
            . $rates['rate_kg'] . ' EUR per kg of chargeable weight. Chargeable weight = the higher of the real weight '
            . "and volume (m3) x 200.\n"
            . "- To send a parcel: Clients page, choose origin and destination on the map, add products, submit and pay online.\n"
            . "- Order statuses: Waiting for payment -> Paid, waiting for a courier -> Initiated (courier accepted) -> "
            . "In Progress (picked up) -> Completed. It can also be Cancelled.\n"
            . "- On hold (Return to Origin): the real weight was higher than declared; the client must pay the extra fee "
            . "online before delivery continues.\n"
            . "- Anyone can track an order by number on the Home page. Logged-in clients see their orders on a map.\n"
            . "- Couriers register on the Login page and are approved by staff; vehicles need valid insurance and inspection.\n"
            . "- Delivery proof: signature or photo.\n"
            . '- The user is ' . ($loggedIn ? 'logged in.' : 'not logged in.') . "\n";
        if ($orderInfo !== null) {
            $prompt .= "\nData from the system for this question (use it, do not change it): " . $orderInfo . "\n";
        }
        return $prompt;
    }

    // One OpenAI-style request (Groq or the free API). null = any problem, so the caller falls back.
    private static function callAi(string $url, string $model, ?string $key, array $messages, array $extra = []): ?string
    {
        $headers = "Content-Type: application/json\r\n";
        if ($key !== null) {
            $headers .= 'Authorization: Bearer ' . $key . "\r\n";
        }
        $context = stream_context_create(['http' => [
            'method'        => 'POST',
            'header'        => $headers,
            'content'       => json_encode(array_merge([
                'model'       => $model,
                'messages'    => $messages,
                'max_tokens'  => 400,
                'temperature' => 0.3,
            ], $extra)),
            'timeout'       => self::TIMEOUT,
            'ignore_errors' => true,
        ]]);

        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            return null;
        }
        $data = json_decode($body, true);
        $text = trim((string) ($data['choices'][0]['message']['content'] ?? ''));
        return $text !== '' ? $text : null;
    }

    // Simple keyword answers, used when the AI is not available.
    private static function scripted(string $question, ?string $orderInfo): string
    {
        if ($orderInfo !== null) {
            return $orderInfo;
        }
        $q = mb_strtolower($question);
        $rates = PricingRepository::get();
        $answers = [
            ['price|cost|how much|preço|custo', 'The price is ' . $rates['fee_base'] . ' EUR + ' . $rates['rate_km']
                . ' EUR per km + ' . $rates['rate_kg'] . ' EUR per kg (the higher of real weight and volume x 200).'],
            ['track|where|status|onde', 'Type your order number (for example #4) and I will tell you its status, or use the tracker on the Home page.'],
            ['send|ship|order|enviar', 'Go to the Clients page, choose origin and destination on the map, add your products and submit the order.'],
            ['register|account|sign up|login|conta', 'Use the Login page to log in or create an account. Courier accounts are approved by our staff.'],
            ['hold|rto|return', 'An order is on hold when the real weight is higher than declared. Pay the extra fee online and delivery continues.'],
        ];
        foreach ($answers as [$words, $answer]) {
            if (preg_match('/' . $words . '/u', $q)) {
                return $answer;
            }
        }
        return 'I can help with prices, sending a parcel, tracking an order (for example #4) and accounts. What do you need?';
    }
}
