<?php
/**
 * Registers MazeSMTP's WordPress Abilities (AI tools).
 *
 * @package MazeSmtp
 * @since   1.2.0
 */

declare(strict_types=1);

namespace MazeSmtp\AI;

defined('ABSPATH') || exit;

use MazeSmtp\Http\Resources\ConnectionResource;
use MazeSmtp\Http\Resources\MessageResource;
use MazeSmtp\Logs\MessageLog;
use MazeSmtp\Mail\Connections;
use MazeSmtp\Mail\DeliveryService;
use MazeSmtp\Mail\FailureClass;
use MazeSmtp\Mail\Transports\TransportRegistry;
use MazeSmtp\Models\Connection;
use MazeSmtp\Models\Message;
use MazeSmtp\Support\Settings;
use Illuminate\MazeSmtp\WordPress\Settings\SettingsRepository;

/**
 * The single registration point for every ability MazeSMTP offers to WordPress core AI (WP 6.9+). Consumers — chat
 * plugins, the REST API, the MCP Adapter, other plugins — read these through wp_get_abilities().
 *
 * Catalogue (owner cut, guide 001 in office/guides): list-connections, list-messages, explain-failure (reads) and
 * test-connection (action, needs the second settings switch). The abilities reuse the REST resources and additionally
 * mask recipient addresses and omit SMTP usernames before returning data to AI consumers.
 *
 * @since 1.0.0
 */
final class Abilities
{
    /** The category every ability registers under. */
    public const CATEGORY = 'maze-smtp';

    /** One test email per connection per minute; a call inside the window is refused. */
    protected const TEST_LOCK_SECONDS = 60;

    /** Whether the complete core Abilities API (or a compatible backport) is available. */
    private static function apiAvailable(): bool
    {
        return function_exists('wp_register_ability') && function_exists('wp_register_ability_category');
    }

    /** Whether the action ability may register (the abilities_allow_actions switch). */
    protected static bool $withActions = false;

    /**
     * Hooks into the Abilities API. Call only once MazeSMTP has booted, the API exists and the feature switch is
     * on; the execute callbacks resolve their services from the plugin container.
     *
     * @since 1.0.0
     *
     * @param bool $withActions Whether the action ability may register.
     */
    public static function register(bool $withActions): void
    {
        if (!self::apiAvailable()) {
            return;
        }

        self::$withActions = $withActions;

        add_action('wp_abilities_api_categories_init', [self::class, 'registerCategory']);
        add_action('wp_abilities_api_init', [self::class, 'registerAbilities']);
    }

    /**
     * @since 1.0.0
     */
    public static function registerCategory(): void
    {
        if (!self::apiAvailable()) {
            return;
        }

        wp_register_ability_category(self::CATEGORY, [
            'label'       => __('MazeSMTP', 'maze-smtp'),
            'description' => __('Mail delivery: connection health, the email log and failure explanations.', 'maze-smtp'),
        ]);
    }

    /**
     * @since 1.0.0
     */
    public static function registerAbilities(): void
    {
        if (!self::apiAvailable()) {
            return;
        }

        self::registerListConnections();
        self::registerListMessages();
        self::registerExplainFailure();

        if (self::$withActions) {
            self::registerTestConnection();
        }
    }

    /**
     * Connection health at a glance — the Connections screen as a tool.
     *
     * @since 1.0.0
     */
    protected static function registerListConnections(): void
    {
        wp_register_ability('maze-smtp/list-connections', [
            'label'               => __('List mail connections', 'maze-smtp'),
            'description'         => __(
                'A page of up to 50 sending connections with mailer, sender, enabled state and health. Use the next cursor for more. No credentials are included.',
                'maze-smtp'
            ),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'after'    => ['type' => 'integer', 'minimum' => 0, 'maximum' => PHP_INT_MAX],
                    'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'                 => 'object',
                'properties'           => [
                    'items'   => [
                        'type'     => 'array',
                        'items'    => [
                            'type'       => 'object',
                            'properties' => [
                                'id'                => ['type' => 'integer', 'minimum' => 1, 'maximum' => PHP_INT_MAX],
                                'name'              => ['type' => 'string', 'maxLength' => 80],
                                'mailer'            => ['type' => 'string', 'maxLength' => 32],
                                'from_email'        => ['type' => 'string', 'maxLength' => 254],
                                'from_name'         => ['type' => 'string', 'maxLength' => 80],
                                'enabled'           => ['type' => 'boolean'],
                                'force_from_email'  => ['type' => 'boolean'],
                                'force_from_name'   => ['type' => 'boolean'],
                                'return_path'       => ['type' => 'boolean'],
                                'available'         => ['type' => 'boolean'],
                                'problem'           => ['type' => ['string', 'null']],
                                'settings'          => [
                                    'type'       => 'object',
                                    'properties' => [
                                        'host'             => ['type' => 'string', 'maxLength' => 253],
                                        'port'             => ['type' => 'integer', 'minimum' => 1, 'maximum' => 65535],
                                        'encryption'       => ['type' => 'string', 'maxLength' => 8],
                                        'auth'             => ['type' => 'boolean'],
                                        'has_password'     => ['type' => 'boolean'],
                                        'password_constant' => ['type' => 'boolean'],
                                        'domain'           => ['type' => 'string', 'maxLength' => 253],
                                        'region'           => ['type' => 'string', 'maxLength' => 2],
                                        'has_api_key'      => ['type' => 'boolean'],
                                        'api_key_constant' => ['type' => 'boolean'],
                                    ],
                                ],
                                'is_default'        => ['type' => 'boolean'],
                                'is_fallback'       => ['type' => 'boolean'],
                            ],
                        ],
                        'maxItems' => 50,
                    ],
                    'mailers' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 20],
                    'meta'    => [
                        'type'                 => 'object',
                        'properties'           => [
                            'total'    => ['type' => 'integer', 'minimum' => 0, 'maximum' => PHP_INT_MAX],
                            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                            'next'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => PHP_INT_MAX],
                        ],
                        'required'             => ['total', 'per_page'],
                        'additionalProperties' => false,
                    ],
                ],
                'required'             => ['items', 'mailers', 'meta'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => static function (array $input): array {
                $connections = maze_smtp()->app()->make(Connections::class);
                $transports  = maze_smtp()->app()->make(TransportRegistry::class);
                $settings    = maze_smtp()->app()->make(Settings::class);

                $all       = $connections->all();
                $after     = max(0, (int) ($input['after'] ?? 0));
                $perPage   = min(50, max(1, (int) ($input['per_page'] ?? 50)));
                $remaining = array_values(array_filter($all, static fn (Connection $c): bool => $c->id > $after));
                $items     = array_slice($remaining, 0, $perPage);
                $meta      = ['total' => count($all), 'per_page' => $perPage];
                if (count($remaining) > count($items) && $items !== []) {
                    $meta['next'] = (int) end($items)->id;
                }

                return [
                    'items'   => array_map(
                        static fn (Connection $c): array => ConnectionResource::presentForAbility($c, $connections, $transports, $settings),
                        $items
                    ),
                    'mailers' => $transports->mailers(),
                    'meta'    => $meta,
                ];
            },
            'permission_callback' => static fn (): bool => current_user_can('manage_options'),
            'meta'                => [
                'annotations'  => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
                'show_in_rest' => true,
            ],
        ]);
    }

    /**
     * The email log as a tool: the same filters as REST, with ability-specific recipient masking.
     *
     * @since 1.0.0
     */
    protected static function registerListMessages(): void
    {
        wp_register_ability('maze-smtp/list-messages', [
            'label'               => __('List email log', 'maze-smtp'),
            'description'         => __(
                'One page of the email log (25 by default, at most 100): status, subject, masked recipient, connection, attempts, last error class. Filter by status, free-text search, connection id and period.',
                'maze-smtp'
            ),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'status'        => ['type' => 'string', 'enum' => Message::STATUSES, 'maxLength' => 20],
                    'search'        => ['type' => 'string', 'maxLength' => 100],
                    'connection_id' => ['type' => 'integer', 'minimum' => 0, 'maximum' => PHP_INT_MAX],
                    'period'        => ['type' => 'string', 'enum' => ['24h', '7d', '30d', '90d']],
                    'before'        => ['type' => 'integer', 'minimum' => 0, 'maximum' => PHP_INT_MAX],
                    'per_page'      => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'                 => 'object',
                'properties'           => [
                    'items' => [
                        'type'     => 'array',
                        'items'    => [
                            'type'       => 'object',
                            'properties' => [
                                'id'         => ['type' => 'integer', 'minimum' => 1, 'maximum' => PHP_INT_MAX],
                                'status'     => ['type' => 'string', 'enum' => Message::STATUSES, 'maxLength' => 20],
                                'subject'    => ['type' => 'string', 'maxLength' => 2000],
                                'to'         => ['type' => 'string', 'maxLength' => 2000],
                                'from_email' => ['type' => 'string', 'maxLength' => 254],
                                'connection_id' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => PHP_INT_MAX],
                                'source'     => [
                                    'type'       => 'object',
                                    'properties' => [
                                        'type' => ['type' => 'string', 'maxLength' => 32],
                                        'slug' => ['type' => 'string', 'maxLength' => 191],
                                        'name' => ['type' => 'string', 'maxLength' => 255],
                                    ],
                                ],
                                'attempts'   => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100],
                                'retries'    => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100],
                                'error_class' => ['type' => ['string', 'null'], 'maxLength' => 32],
                                'next_attempt_at' => ['type' => ['string', 'null'], 'maxLength' => 32],
                                'created_at'      => ['type' => ['string', 'null'], 'maxLength' => 32],
                                'sent_at'         => ['type' => ['string', 'null'], 'maxLength' => 32],
                            ],
                        ],
                        'maxItems' => 100,
                    ],
                    'meta'  => [
                        'type'                 => 'object',
                        'properties'           => [
                            'total'    => ['type' => 'integer', 'minimum' => 0, 'maximum' => PHP_INT_MAX],
                            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                            'next'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => PHP_INT_MAX],
                        ],
                        'required'             => ['total', 'per_page'],
                        'additionalProperties' => false,
                    ],
                ],
                'required'             => ['items', 'meta'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => static function (array $input): array {
                $perPage = min(100, max(1, (int) ($input['per_page'] ?? 25)));
                $page    = maze_smtp()->app()->make(MessageLog::class)->page(
                    [
                        'status'        => sanitize_key((string) ($input['status'] ?? '')),
                        'search'        => sanitize_text_field((string) ($input['search'] ?? '')),
                        'connection_id' => (int) ($input['connection_id'] ?? 0),
                        'period'        => sanitize_key((string) ($input['period'] ?? '')),
                    ],
                    max(0, (int) ($input['before'] ?? 0)),
                    $perPage
                );

                $meta = ['total' => $page['total'], 'per_page' => $perPage];
                if ($page['next'] !== null) {
                    $meta['next'] = $page['next'];
                }

                return [
                    'items' => array_map([MessageResource::class, 'abilitySummary'], $page['items']),
                    'meta'  => $meta,
                ];
            },
            'permission_callback' => static fn (): bool => current_user_can('manage_options'),
            'meta'                => [
                'annotations'  => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
                'show_in_rest' => true,
            ],
        ]);
    }

    /**
     * Why a message failed, from the deterministic knowledge base — no LLM, no network.
     *
     * @since 1.0.0
     */
    protected static function registerExplainFailure(): void
    {
        wp_register_ability('maze-smtp/explain-failure', [
            'label'               => __('Explain a failed email', 'maze-smtp'),
            'description'         => __(
                'Explains why a message in the email log failed: the failure class in plain language, whether another try can succeed, the common causes and the next steps to fix it. Takes the message id returned by list-messages.',
                'maze-smtp'
            ),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'message_id' => ['type' => 'integer', 'minimum' => 1, 'maximum' => PHP_INT_MAX],
                ],
                'required'             => ['message_id'],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'                 => 'object',
                'properties'           => [
                    'found'       => ['type' => 'boolean'],
                    'error_class' => ['type' => 'string'],
                    'error'       => ['type' => 'string'],
                    'retryable'   => ['type' => 'boolean'],
                    'meaning'     => ['type' => 'string'],
                    'causes'      => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 160], 'maxItems' => 6],
                    'next_steps'  => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 160], 'maxItems' => 6],
                ],
                'required'             => ['found'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => static function (array $input): array {
                $message = maze_smtp()->app()->make(MessageLog::class)->findDetail((int) ($input['message_id'] ?? 0));

                if (!$message instanceof Message || $message->status !== Message::FAILED) {
                    return ['found' => false];
                }

                $class = FailureClass::tryFrom((string) $message->error_class) ?? FailureClass::Unknown;

                return [
                    'found'       => true,
                    'error_class' => $class->value,
                    'error'       => MessageResource::maskAbilityText((string) ($message->last_error ?? '')),
                    'retryable'   => $class->isRetryable(),
                ] + FailureKnowledgeBase::entry($class);
            },
            'permission_callback' => static fn (): bool => current_user_can('manage_options'),
            'meta'                => [
                'annotations'  => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
                'show_in_rest' => true,
            ],
        ]);
    }

    /**
     * The only action: one real test email, optionally forced through one connection — the same lifecycle as the
     * admin "send test email" (source maze-smtp:test), so the log tells one story.
     *
     * @since 1.0.0
     */
    protected static function registerTestConnection(): void
    {
        wp_register_ability('maze-smtp/test-connection', [
            'label'               => __('Send a test email', 'maze-smtp'),
            'description'         => __(
                'Sends one real test email through the default connection, or through one chosen connection when its id is given (no fallback, no retry for it). Returns the logged message with its attempts as the report. Sends real mail; one call per connection per minute.',
                'maze-smtp'
            ),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'to'            => ['type' => 'string', 'maxLength' => 254],
                    'connection_id' => ['type' => 'integer', 'minimum' => 1, 'maximum' => PHP_INT_MAX],
                ],
                'required'             => ['to'],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'                 => 'object',
                'properties'           => [
                    'sent'    => ['type' => 'boolean'],
                    'reason'  => ['type' => 'string', 'enum' => ['invalid_recipient', 'unknown_connection', 'test_rate_limited', 'message_not_logged']],
                    'message' => ['type' => 'object'],
                ],
                'required'             => ['sent'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => static function (array $input): array|\WP_Error {
                $app         = maze_smtp()->app();
                $connections = $app->make(Connections::class);

                $to = sanitize_email((string) ($input['to'] ?? ''));
                if (!is_email($to)) {
                    return ['sent' => false, 'reason' => 'invalid_recipient'];
                }

                $connectionId = (int) ($input['connection_id'] ?? 0);
                if ($connectionId > 0 && $connections->find($connectionId) === null) {
                    return ['sent' => false, 'reason' => 'unknown_connection'];
                }

                $settingsStore = $app->make(SettingsRepository::class);
                $primary       = $connections->primary();
                $lockId        = $connectionId > 0 ? $connectionId : (int) ($primary->id ?? 0);
                $lock          = 'ability_test_' . $lockId;
                if ($settingsStore->getTransient($lock) !== null) {
                    return ['sent' => false, 'reason' => 'test_rate_limited'];
                }
                if (!$settingsStore->setTransient($lock, 1, self::TEST_LOCK_SECONDS)) {
                    return new \WP_Error(
                        'maze_smtp_test_rate_limit_unavailable',
                        __('The test email was not sent because the rate limit could not be enforced.', 'maze-smtp')
                    );
                }

                $site    = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
                /* translators: %s: site name. */
                $subject = sprintf(__('MazeSMTP test email from %s', 'maze-smtp'), $site);

                $delivery = $app->make(DeliveryService::class);
                $before   = (int) (Message::query()->select('id')->orderBy('id', 'desc')->first()->id ?? 0);

                $delivery->forceNext($connectionId > 0 ? $connectionId : null, 'maze-smtp:test');
                try {
                    $sent = wp_mail($to, $subject, self::testBody($site), ['Content-Type: text/html; charset=UTF-8']);
                } catch (\Throwable) {
                    return new \WP_Error(
                        'maze_smtp_test_failed',
                        __('The test email could not be completed. Check the MazeSMTP email log.', 'maze-smtp')
                    );
                } finally {
                    // Another plugin may have short-circuited wp_mail() before MazeSMTP saw it: never route a later email.
                    $delivery->forceNext(null);
                }

                $message = $app->make(MessageLog::class)->latestDetailAfter($before, 'maze-smtp:test');

                $result = ['sent' => (bool) $sent];
                if ($message instanceof Message) {
                    $result['message'] = MessageResource::abilityDetail($message);
                } else {
                    $result['reason'] = 'message_not_logged';
                }

                return $result;
            },
            'permission_callback' => static fn (): bool => current_user_can('manage_options'),
            'meta'                => [
                'annotations'  => ['readonly' => false, 'destructive' => false, 'idempotent' => false],
                'show_in_rest' => true,
            ],
        ]);
    }

    /**
     * The test email's body: the admin test's wording, marked as ability-triggered.
     *
     * @since 1.0.0
     */
    protected static function testBody(string $site): string
    {
        $time = wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'));

        return '<!doctype html><html><body style="font-family:-apple-system,Segoe UI,Roboto,sans-serif;color:#0f172a;line-height:1.5">'
            . '<h2 style="margin:0 0 12px">' . esc_html__('It works!', 'maze-smtp') . '</h2>'
            /* translators: %s: site name. */
            . '<p>' . esc_html(sprintf(__('This test email was sent by a MazeSMTP ability on %s.', 'maze-smtp'), $site)) . '</p>'
            /* translators: %s: date and time. */
            . '<p style="color:#64748b;font-size:13px">' . esc_html(sprintf(__('Sent %s.', 'maze-smtp'), (string) $time)) . '</p>'
            . '</body></html>';
    }
}
