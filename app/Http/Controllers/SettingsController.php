<?php
/**
 * Settings REST controller.
 *
 * @package MazeSmtp
 * @since   0.1.0
 */

declare(strict_types=1);

namespace MazeSmtp\Http\Controllers;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Http\JsonResponse;
use Illuminate\MazeSmtp\Http\Request;
use Illuminate\MazeSmtp\Routing\Controller;
use MazeSmtp\Mail\Connections;
use MazeSmtp\Support\Settings;

/**
 * `GET /settings` and `PUT /settings` (partial updates; unknown keys are ignored).
 *
 * @since 0.1.0
 */
class SettingsController extends Controller
{
    public function __construct(protected Settings $settings, protected Connections $connections)
    {
        parent::__construct();
    }

    public function show(): JsonResponse
    {
        return $this->ok($this->settings->all());
    }

    public function update(Request $request): JsonResponse
    {
        $values = array_intersect_key($request->all(), Settings::DEFAULTS);
        $errors = [];

        foreach (['default_connection_id', 'fallback_connection_id'] as $role) {
            if (isset($values[$role]) && (int) $values[$role] !== 0 && $this->connections->find((int) $values[$role]) === null) {
                $errors[$role][] = __('That connection does not exist.', 'maze-smtp');
            }
        }

        $default  = (int) ($values['default_connection_id'] ?? $this->settings->int('default_connection_id'));
        $fallback = (int) ($values['fallback_connection_id'] ?? $this->settings->int('fallback_connection_id'));
        if ($fallback !== 0 && $fallback === $default) {
            $errors['fallback_connection_id'][] = __('The fallback must be a different connection from the default.', 'maze-smtp');
        }

        if (isset($values['retention_days']) && ((int) $values['retention_days'] < 0 || (int) $values['retention_days'] > 3650)) {
            $errors['retention_days'][] = __('Keep logs between 0 (forever) and 3650 days.', 'maze-smtp');
        }

        if ($errors !== []) {
            return $this->validationError($errors);
        }

        $refused = $this->settings->update($values);
        if ($refused !== []) {
            // A refused write must not be reported as saved: the settings screen shows this message, not a success.
            /* translators: %s: comma-separated names of settings the database refused to save. */
            return $this->error(sprintf(__('These settings were not saved: %s. Check the database, then try again.', 'maze-smtp'), implode(', ', $refused)), 500);
        }

        return $this->ok($this->settings->all());
    }
}
