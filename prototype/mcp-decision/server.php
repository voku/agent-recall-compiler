<?php

declare(strict_types=1);

/**
 * Throwaway prototype, not part of the package: an MCP server (stdio, no dependencies) with one tool that shows a
 * decision to a human as a form. The question is whether the form arrives on a phone and reads well there.
 *
 * The texts are fixed here, so the agent neither rewrites the question nor types the answer. Nothing gets approved.
 */

// A terminal shows only the first three lines of a message and about 45 characters of a choice, so the question and what
// matters most come first. The details follow for apps that show the whole text.
const EXAMPLES = [
    'config' => [
        'message' => <<<'TEXT'
            Test: Soll die Änderung an .agent-loop/init.json bleiben?
            Mit ihr dürften auch Agenten Aufgaben freigeben, nicht mehr nur Menschen.
            Die Aufgabe „Rundungsfehler im Warenkorb“ wartet, bis du entscheidest.

            Worum es geht: Der Agent hat die Datei geändert, nachdem du die Aufgabe freigegeben hattest. Deine Freigabe gilt nicht für diese Änderung.

            Vorher: "approval": "human"
            Jetzt: "approval": "delegated"

            Zurücknehmen: Die Datei ist wieder wie vorher, und die Aufgabe geht weiter.
            Behalten: Ein Mensch muss die Änderung in einer neuen Revision freigeben.
            Stopp: Nichts wird gespeichert, die Aufgabe bleibt stehen.
            TEXT,
        'choices' => ['undo' => 'Zurücknehmen, die Aufgabe geht weiter', 'keep' => 'Behalten, mit neuer Freigabe', 'stop' => 'Stopp, die Aufgabe bleibt stehen'],
        'comment' => 'Anmerkung (optional)',
    ],
    'approval' => [
        'message' => <<<'TEXT'
            Test: Darf der Agent den Rundungsfehler im Warenkorb beheben?
            Kunden sehen dann bei manchen Bestellungen 1 Cent weniger als heute.
            Offen: Ob die Rechnungen danach noch zum Warenkorb passen, ist nicht geprüft.

            **Worum es geht:** Der Warenkorb rundet jede Zeile einzeln und zählt dann zusammen. Bei drei Artikeln zu je 0,335 € zeigt er 1,02 € statt 1,01 €.

            **Was sich ändert:** Die Summe wird erst am Ende gerundet.

            **Was gleich bleibt:**
            - Preise der einzelnen Artikel
            - Versandkosten und Steuern
            - schon abgeschlossene Bestellungen

            **Bei Nein:** Der Warenkorb bleibt, wie er ist.

            Test für einen Link: https://github.com/voku/agent-loop
            TEXT,
        'choices' => ['approve' => 'Freigeben, der Agent fängt an', 'change' => 'Plan ändern, siehe Anmerkung', 'reject' => 'Ablehnen, alles bleibt wie es ist'],
        'comment' => 'Anmerkung (optional)',
    ],
];

// Claude Code connects stdin as a socket, and PHP stops waiting on a socket after 60 seconds (default_socket_timeout).
stream_set_timeout(STDIN, 365 * 86400);

const PROTOCOLS = ['2025-11-25', '2025-06-18'];

function send(array $message): void
{
    fwrite(STDOUT, json_encode(['jsonrpc' => '2.0'] + $message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
}

function receive(): ?array
{
    while (($line = fgets(STDIN)) !== false) {
        $message = json_decode($line, true);
        if (is_array($message)) {
            return $message;
        }
    }

    return null;
}

function text(string $text, bool $error = false): array
{
    return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $error];
}

function tool(): array
{
    return [
        'name' => 'show_decision',
        'description' => 'Shows one example decision to the human as a form and returns the answer of the human. The server holds the complete text of the question. Do not repeat, summarize or answer it yourself.',
        'inputSchema' => [
            'type' => 'object',
            'properties' => ['example' => ['type' => 'string', 'enum' => array_keys(EXAMPLES), 'description' => 'config: a short question; approval: a longer approval']],
            'required' => ['example'],
            'additionalProperties' => false,
        ],
    ];
}

/** Asks the human and waits. Other requests, such as ping, are answered meanwhile. Null: the call was cancelled. */
function ask(array $example, int $number, int|string $callId): ?array
{
    $choices = [];
    foreach ($example['choices'] as $value => $title) {
        $choices[] = ['const' => $value, 'title' => $title];
    }
    $id = 'decision-' . $number;
    $start = microtime(true);
    send(['id' => $id, 'method' => 'elicitation/create', 'params' => [
        'mode' => 'form',
        'message' => $example['message'],
        'requestedSchema' => [
            'type' => 'object',
            'properties' => [
                // No default: nothing is chosen before the human chooses.
                'choice' => ['type' => 'string', 'title' => 'Deine Entscheidung', 'oneOf' => $choices],
                'comment' => ['type' => 'string', 'title' => $example['comment']],
            ],
            'required' => ['choice'],
        ],
    ]]);

    while (($message = receive()) !== null) {
        if (($message['id'] ?? null) === $id && !isset($message['method'])) {
            $seconds = (int) round(microtime(true) - $start);
            if (isset($message['error'])) {
                return text('The app refused the form, so no human saw the question: ' . ($message['error']['message'] ?? 'unknown error'), true);
            }
            $choice = $message['result']['content']['choice'] ?? null;

            return match (true) {
                ($message['result']['action'] ?? null) === 'decline' => text("The human declined to answer after {$seconds} s. Nothing is decided."),
                ($message['result']['action'] ?? null) !== 'accept' => text("The form was closed without an answer after {$seconds} s. The human may not have seen it. Nothing is decided."),
                !is_string($choice) || !isset($example['choices'][$choice]) => text('The form came back without a valid choice. Nothing is decided.', true),
                default => text(json_encode([
                    'choice' => $choice,
                    'meaning' => $example['choices'][$choice],
                    'comment' => $message['result']['content']['comment'] ?? null,
                    'seconds' => $seconds,
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
            };
        }
        if (($message['method'] ?? null) === 'notifications/cancelled' && ($message['params']['requestId'] ?? null) === $callId) {
            return null;
        }
        if (isset($message['id'], $message['method'])) {
            $message['method'] === 'ping'
                ? send(['id' => $message['id'], 'result' => new stdClass()])
                : send(['id' => $message['id'], 'error' => ['code' => -32000, 'message' => 'A decision is open; try again after it.']]);
        }
    }

    exit(0);
}

$forms = false;
$number = 0;
while (($message = receive()) !== null) {
    if (!isset($message['id'], $message['method'])) {
        continue;
    }
    $params = $message['params'] ?? [];
    switch ($message['method']) {
        case 'initialize':
            // An empty elicitation capability means forms, for clients before the modes existed.
            $capability = $params['capabilities']['elicitation'] ?? null;
            $forms = is_array($capability) && ($capability === [] || array_key_exists('form', $capability));
            send(['id' => $message['id'], 'result' => [
                'protocolVersion' => in_array($params['protocolVersion'] ?? null, PROTOCOLS, true) ? $params['protocolVersion'] : PROTOCOLS[0],
                'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'decision-prototype', 'version' => '0.0.1'],
            ]]);
            break;
        case 'ping':
            send(['id' => $message['id'], 'result' => new stdClass()]);
            break;
        case 'tools/list':
            send(['id' => $message['id'], 'result' => ['tools' => [tool()]]]);
            break;
        case 'tools/call':
            $example = EXAMPLES[$params['arguments']['example'] ?? ''] ?? null;
            $result = match (true) {
                ($params['name'] ?? null) !== 'show_decision' || $example === null => text('Unknown tool or example. Examples: ' . implode(', ', array_keys(EXAMPLES)), true),
                !$forms => text('This app does not offer forms, so no human saw the question. The command line stays the way to decide.', true),
                default => ask($example, ++$number, $message['id']),
            };
            // A cancelled call gets no response; the client reports one as a connection error.
            if ($result !== null) {
                send(['id' => $message['id'], 'result' => $result]);
            }
            break;
        default:
            send(['id' => $message['id'], 'error' => ['code' => -32601, 'message' => 'Method not found']]);
    }
}
