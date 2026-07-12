<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Base Controller — provides render, redirect, JSON, flash, and input helpers.
 *
 * All web controllers MUST extend this class.
 */
abstract class Controller
{
    /**
     * Render a view inside the main layout.
     *
     * @param string $viewPath View path relative to templates/ (without .php)
     * @param array  $data     Variables to extract into the view
     * @param string $layout   Layout name (default 'layout')
     */
    protected function render(string $viewPath, array $data = [], string $layout = 'layout'): void
    {
        extract($data);

        // Read and clear flash messages
        $flash = $_SESSION['flash'] ?? null;
        if ($flash) {
            unset($_SESSION['flash']);
        }

        // Buffer view content
        ob_start();
        $viewFile = __DIR__ . '/../../templates/' . $viewPath . '.php';

        if (file_exists($viewFile)) {
            require $viewFile;
        } else {
            echo "View file not found: {$viewPath}";
        }

        $content = ob_get_clean();

        // Include layout which wraps the content
        require_once __DIR__ . '/../../templates/' . $layout . '.php';
    }

    /**
     * Render a partial view (no layout). Useful for HTMX responses.
     */
    protected function renderPartial(string $viewPath, array $data = []): void
    {
        extract($data);
        $viewFile = __DIR__ . '/../../templates/' . $viewPath . '.php';

        if (file_exists($viewFile)) {
            require $viewFile;
        } else {
            echo "Partial view not found: {$viewPath}";
        }
    }

    /**
     * Return a JSON response and exit.
     *
     * @param array $data       Response data
     * @param int   $statusCode HTTP status code
     */
    protected function jsonResponse(array $data, int $statusCode = 200): never
    {
        http_response_code($statusCode);
        header('Content-Type: application/json');
        echo json_encode($data);
        exit;
    }

    /**
     * Redirect (PRG pattern). HTMX-aware: emits HX-Redirect header.
     */
    protected function redirect(string $path): never
    {
        if ($this->isHtmx()) {
            http_response_code(200);
            header('HX-Redirect: ' . $path);
        } else {
            header('Location: ' . $path);
        }
        exit;
    }

    /**
     * Set a flash message in session (with HTMX trigger support).
     *
     * @param string $type    Flash type: success, error, warning, info
     * @param string $message Message text
     */
    protected function addFlash(string $type, string $message): void
    {
        $_SESSION['flash'] = [
            'type'    => $type,
            'message' => $message,
        ];

        if ($this->isHtmx()) {
            $existingHeader = $this->getHeader('HX-Trigger');
            $triggers = $existingHeader ? json_decode($existingHeader, true) : [];
            $triggers['showMessage'] = ['type' => $type, 'message' => $message];
            header_remove('HX-Trigger');
            header('HX-Trigger: ' . json_encode($triggers));
        }
    }

    /**
     * Read and clear flash messages from session.
     */
    protected function getFlash(): array
    {
        $flash = $_SESSION['flash'] ?? [];
        if ($flash) {
            unset($_SESSION['flash']);
        }
        return $flash;
    }

    // --- Request Helpers ---

    protected function isPost(): bool
    {
        return $_SERVER['REQUEST_METHOD'] === 'POST';
    }

    protected function isHtmx(): bool
    {
        return isset($_SERVER['HTTP_HX_REQUEST']);
    }

    protected function getPost(string $key, mixed $default = ''): mixed
    {
        return $_POST[$key] ?? $default;
    }

    protected function getInt(string $key, int $default = 0): int
    {
        return isset($_POST[$key]) ? (int)$_POST[$key] : $default;
    }

    protected function getQuery(string $key, mixed $default = ''): mixed
    {
        return $_GET[$key] ?? $default;
    }

    protected function getQueryInt(string $key, int $default = 0): int
    {
        return isset($_GET[$key]) ? (int)$_GET[$key] : $default;
    }

    protected function getPostString(string $key, string $default = ''): string
    {
        return trim((string)($_POST[$key] ?? $default));
    }

    protected function getRefererPath(): string
    {
        $referer = $_SERVER['HTTP_REFERER'] ?? '';
        if ($referer === '') {
            return '';
        }
        return (string)parse_url($referer, PHP_URL_PATH);
    }

    // --- Auth Helpers ---

    /**
     * Check if the current user is authenticated.
     */
    protected function isAuthenticated(): bool
    {
        return isset($_SESSION['user_id']);
    }

    /**
     * Require authentication. Redirect to /login if not authenticated.
     */
    protected function requireAuthOrRedirect(): void
    {
        if (!$this->isAuthenticated()) {
            $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'] ?? '/';
            $_SESSION['flash'] = [
                'type'    => 'info',
                'message' => trans('auth.login_required'),
            ];
            if (isset($_SERVER['HTTP_HX_REQUEST'])) {
                http_response_code(200);
                header('HX-Redirect: /login');
            } else {
                header('Location: /login');
            }
            exit;
        }
    }

    /**
     * Require a specific role or redirect with flash.
     *
     * @param string $role         Required role (e.g. 'owner', 'admin')
     * @param string $fallback     Redirect URL on failure
     * @param string $flashMessage Custom flash message
     */
    protected function requireRoleOrFlash(string $role, string $fallback = '/', string $flashMessage = ''): void
    {
        $roles = $_SESSION['user_roles'] ?? [];
        if (!in_array($role, $roles, true)) {
            $this->addFlash('error', $flashMessage !== '' ? $flashMessage : trans('api.errors.unauthorized'));
            $this->redirect($fallback);
        }
    }

    /**
     * Check if the current user has any of the given roles.
     *
     * @param array $roles Array of role strings
     */
    protected function hasAnyRole(array $roles): bool
    {
        $userRoles = $_SESSION['user_roles'] ?? [];
        foreach ($roles as $role) {
            if (in_array($role, $userRoles, true)) {
                return true;
            }
        }
        return false;
    }

    // --- Internal ---

    private function getHeader(string $name): ?string
    {
        foreach (headers_list() as $header) {
            if (stripos($header, $name . ':') === 0) {
                return trim(substr($header, strlen($name) + 1));
            }
        }
        return null;
    }
}