<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;

/**
 * گفت‌وگو با هوش مصنوعی همراه با «ابزار» (function calling) — مشترک بینِ ماهوی سایت و باتِ پیام‌رسان.
 * برای ChatGPT و سازگارها (DeepSeek، Gemini، OpenRouter، واسطه‌های ایرانی) و Claude.
 */
class AiTools
{
    /**
     * [name => [description, properties]] → قالبِ هر سرویس.
     *
     * @param  array<string,array{0:string,1:array}>  $tools
     */
    public static function schemas(string $family, array $tools): array
    {
        $out = [];
        foreach ($tools as $name => [$desc, $props]) {
            $schema = ['type' => 'object', 'properties' => (object) $props];
            // ابزارِ بی‌پارامتر: Gemini و بعضی واسطه‌ها «properties»ِ خالی را رد می‌کنند و کلِ درخواست ۴۰۰ می‌شود
            $out[] = $family === 'anthropic'
                ? ['name' => $name, 'description' => $desc, 'input_schema' => $schema]
                : ['type' => 'function', 'function' => ['name' => $name, 'description' => $desc] + ($props ? ['parameters' => $schema] : [])];
        }

        return $out;
    }

    /**
     * یک نوبت. $last: دیگر ابزار نخواه و جواب را بنویس.
     *
     * @return array{ok:bool, status?:int, error?:string, text?:string, calls?:array, raw?:array}
     */
    public static function call(string $provider, string $key, string $sys, array $msgs, array $tools, bool $last): array
    {
        return AiConfig::family($provider) === 'anthropic'
            ? self::anthropic($key, $sys, $msgs, $tools, $last)
            : self::openAi($key, $provider, $sys, $msgs, $tools, $last);
    }

    /* ─────────────── OpenAI و سازگارها ─────────────── */

    private static function openAi(string $key, string $p, string $sys, array $msgs, array $tools, bool $last): array
    {
        $body = ['model' => AiConfig::model($p), 'max_tokens' => 1200, 'temperature' => 0.2,
            'messages' => array_merge([['role' => 'system', 'content' => $sys]], $msgs),
            'tools' => $tools, 'tool_choice' => $last ? 'none' : 'auto'];
        $res = AiConfig::postChat($key, $body, 40, $p);
        if ($res->status() === 400 && isset($body['tool_choice'])) {
            unset($body['tool_choice']);   // بعضی واسطه‌ها/مدل‌ها tool_choice را نمی‌شناسند
            $res = AiConfig::postChat($key, $body, 40, $p);
        }
        if (! $res->successful()) {
            return ['ok' => false, 'status' => $res->status(), 'error' => AiChat::friendly($res->status(), (string) (data_get($res->json(), 'error.message') ?: $res->body()))];
        }
        $m = (array) data_get($res->json(), 'choices.0.message', []);
        $calls = [];
        foreach ((array) ($m['tool_calls'] ?? []) as $tc) {
            $args = json_decode((string) data_get($tc, 'function.arguments', '{}'), true);
            $calls[] = ['id' => (string) ($tc['id'] ?? uniqid('t')), 'name' => (string) data_get($tc, 'function.name', ''), 'args' => is_array($args) ? $args : []];
        }

        return ['ok' => true, 'text' => (string) ($m['content'] ?? ''), 'calls' => $calls, 'raw' => $m];
    }

    /* ─────────────── Claude ─────────────── */

    private static function anthropic(string $key, string $sys, array $msgs, array $tools, bool $last): array
    {
        $body = ['model' => AiConfig::model('anthropic'), 'max_tokens' => 1200, 'temperature' => 0.2, 'system' => $sys,
            'messages' => $msgs, 'tools' => $tools] + ($last ? ['tool_choice' => ['type' => 'none']] : []);
        $res = Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json'])
            ->timeout(40)->post((AiConfig::base('anthropic') ?: 'https://api.anthropic.com/v1') . '/messages', $body);
        if ($res->status() === 400 && str_contains(strtolower($res->body()), 'temperature')) {
            unset($body['temperature']);
            $res = Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json'])
                ->timeout(40)->post((AiConfig::base('anthropic') ?: 'https://api.anthropic.com/v1') . '/messages', $body);
        }
        if (! $res->successful()) {
            return ['ok' => false, 'status' => $res->status(), 'error' => AiChat::friendly($res->status(), (string) (data_get($res->json(), 'error.message') ?: $res->body()))];
        }
        $blocks = (array) data_get($res->json(), 'content', []);
        $calls = [];
        $text = '';
        foreach ($blocks as $b) {
            if (($b['type'] ?? '') === 'tool_use') {
                $calls[] = ['id' => (string) $b['id'], 'name' => (string) $b['name'], 'args' => (array) ($b['input'] ?? [])];
            } elseif (($b['type'] ?? '') === 'text') {
                $text .= $b['text'];
            }
        }

        return ['ok' => true, 'text' => $text, 'calls' => $calls, 'raw' => $blocks];
    }

    /** افزودنِ نوبتِ مدل و نتیجه‌ی ابزارها به گفتگو. */
    public static function append(string $family, array &$msgs, array $r, array $results): void
    {
        if ($family === 'anthropic') {
            $msgs[] = ['role' => 'assistant', 'content' => $r['raw']];
            $msgs[] = ['role' => 'user', 'content' => array_map(fn ($x) => ['type' => 'tool_result', 'tool_use_id' => $x['id'], 'content' => $x['content']], $results)];

            return;
        }
        $assistant = ['role' => 'assistant', 'content' => $r['raw']['content'] ?? null, 'tool_calls' => $r['raw']['tool_calls'] ?? []];
        $msgs[] = $assistant;
        foreach ($results as $x) {
            $msgs[] = ['role' => 'tool', 'tool_call_id' => $x['id'], 'content' => $x['content']];
        }
    }
}
