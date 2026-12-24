<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Exceptions\HttpException;
use App\Core\Exceptions\ValidationException;
use App\Core\Exceptions\EntitlementException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use App\Core\Support\Logger;
use Throwable;

final class ErrorHandler
{
    public function __construct(private App $app)
    {
    }

    public function register(): void
    {
        error_reporting(E_ALL);
        ini_set('display_errors', '0');
        set_error_handler(function (int $level, string $message, string $file = '', int $line = 0): bool {
            if (!(error_reporting() & $level)) {
                return false;
            }
            throw new \ErrorException($message, 0, $level, $file, $line);
        });
    }

    public function render(Throwable $e, Request $request): Response
    {
        $status = $e instanceof HttpException ? $e->status() : 500;
        if ($status >= 500) {
            $this->app->get(Logger::class)->error($e->getMessage(), [
                'exception' => $e,
                'method' => $request->method(),
                'path' => $request->path(),
                'user_id' => $request->attribute('user')['id'] ?? null,
            ]);
        }

        $debug = $this->app->isDebug();
        $message = $e instanceof HttpException ? $e->getMessage() : ($debug ? $e->getMessage() : 'An unexpected error occurred. Please try again.');

        if ($request->wantsJson()) {
            $body = ['error' => [
                'code' => $e instanceof HttpException ? $e->errorCode() : 'server_error',
                'message' => $message,
            ]];
            if ($e instanceof ValidationException) {
                $body['error']['fields'] = $e->errors();
            }
            if ($e instanceof EntitlementException) {
                $body['error']['feature'] = $e->feature();
            }
            if ($debug && !$e instanceof HttpException) {
                $body['error']['debug'] = ['exception' => $e::class, 'file' => $e->getFile() . ':' . $e->getLine()];
            }
            $response = Response::json($body, $status);
        } elseif ($e instanceof ValidationException && $request->method() !== 'GET') {
            $session = $this->app->get(Session::class);
            $session->flash('errors', $e->errors());
            $session->flash('old', array_diff_key($request->all(), array_flip(['password', 'password_confirmation', '_token', 'current_password'])));
            $back = (string) $request->header('Referer', '/');
            return Response::redirect(parse_url($back, PHP_URL_PATH) ?: '/');
        } elseif ($status === 401) {
            return Response::redirect('/login');
        } elseif ($status === 419) {
            $this->app->get(Session::class)->flash('error', $message);
            return Response::redirect('/login');
        } else {
            try {
                $html = $this->app->get(View::class)->render('errors.error', [
                    'status' => $status,
                    'message' => $message,
                    'trace' => $debug && $status >= 500 ? $e->getTraceAsString() : null,
                ]);
            } catch (Throwable) {
                $html = '<h1>' . $status . '</h1><p>' . e($message) . '</p>';
            }
            $response = Response::html($html, $status);
        }
        if ($e instanceof HttpException) {
            foreach ($e->headers() as $k => $v) {
                $response->header($k, $v);
            }
        }
        return $response;
    }
}
