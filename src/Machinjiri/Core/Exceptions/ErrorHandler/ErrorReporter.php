<?php

namespace Mlangeni\Machinjiri\Core\Exceptions\ErrorHandler;

use Mlangeni\Machinjiri\Core\Container;
use Mlangeni\Machinjiri\Core\Artisans\Logging\Logger;
use Mlangeni\Machinjiri\Core\Artisans\Events\EventListener;
use Mlangeni\Machinjiri\Core\Transport\Mail\{MailManager, MailMessage};
use Mlangeni\Machinjiri\Core\Http\{HttpRequest, HttpResponse};
use Mlangeni\Machinjiri\Core\Performance\Insight\Insight;

class ErrorReporter
{
    private static bool $reportErrors = false;
    private static ?EventListener $eventListener = null;
    private static ?Logger $logger = null;
    private static ?MailManager $mailManager = null;

    public static function setReportErrors(bool $report): void
    {
        self::$reportErrors = $report;
    }

    public static function setEventListener(EventListener $listener): void
    {
        self::$eventListener = $listener;
    }

    public static function getEventListener(): EventListener
    {
        return self::$eventListener;
    }

    public static function setLogger(Logger $logger): void
    {
        self::$logger = $logger;
    }

    public static function setMailManager(MailManager $manager): void
    {
        self::$mailManager = $manager;
    }

    public static function reportException(\Throwable $exception, array $context = []): void
    {
        Insight::current()?->recordException($exception);

        // Trigger event
        self::$eventListener?->trigger('exception.reported', [
            'exception' => $exception,
            'context'   => $context,
        ]);

        // Log
        ErrorLogger::logError($exception, $context);

        // Email notification if enabled
        if (self::$reportErrors) {
            self::sendErrorReport($exception, $context);
            self::notifyAboutError($exception, $context);
        }
    }

    private static function sendErrorReport(\Throwable $exception, array $context): void
    {
        $supportEmail = getenv('APP_SUPPORT_EMAIL') ?: getenv('SUPPORT_EMAIL');
        if (empty($supportEmail)) {
            self::$logger?->warning('Error reporting enabled but APP_SUPPORT_EMAIL is not set');
            return;
        }

        try {
            if (!self::$mailManager) {
                $container = Container::getInstance();
                if ($container && $container->bound(MailManager::class)) {
                    self::$mailManager = $container->resolve(MailManager::class);
                } else {
                    self::$logger?->warning('MailManager not available for error report');
                    return;
                }
            }

            $subject = sprintf(
                '[ERROR] %s: %s in %s on line %d',
                get_class($exception),
                substr($exception->getMessage(), 0, 100),
                basename($exception->getFile()),
                $exception->getLine()
            );

            $textBody = self::buildErrorReportText($exception, $context);
            $htmlBody = self::buildErrorReportHtml($exception, $context);

            $message = (new MailMessage())
                ->from($supportEmail, 'Error Handler')
                ->to($supportEmail)
                ->subject($subject)
                ->html($htmlBody, $textBody)
                ->priority(1);

            self::$mailManager->send($message);
            self::$logger?->info('Error report email sent to ' . $supportEmail);
        } catch (\Throwable $e) {
            self::$logger?->error("Failed to send error report email: " . $e->getMessage());
        }
    }

    private static function buildErrorReportText(\Throwable $exception, array $context): string
    {
        $request = self::request();
        
        $timestamp = date('Y-m-d H:i:s');
        $report = "============================================================\n";
        $report .= "                ERROR REPORT - {$timestamp}\n";
        $report .= "============================================================\n\n";
        $report .= "Exception Class: " . get_class($exception) . "\n";
        $report .= "Code: " . $exception->getCode() . "\n";
        $report .= "Message: " . $exception->getMessage() . "\n";
        $report .= "File: " . $exception->getFile() . "\n";
        $report .= "Line: " . $exception->getLine() . "\n\n";
        $report .= "--- Request Context ---\n";
        $report .= "URI: {$request->getMethod()} {$request->getUri()}\n";
        $report .= "IP: {$request->getServerParam("REMOTE_ADDR")}\n";
        $report .= "User Agent: {$request->getServerParam("HTTP_USER_AGENT")}\n";
        $report .= "Session ID: " . (session_id() ?: 'none') . "\n";
        $report .= "Memory: " . (memory_get_usage(true) / 1024 / 1024) . " MB (Peak: " . (memory_get_peak_usage(true) / 1024 / 1024) . " MB)\n\n";
        $report .= "--- Additional Context ---\n";
        $report .= empty($context) ? "(none)\n" : print_r($context, true) . "\n";
        $report .= "\n--- Stack Trace ---\n" . $exception->getTraceAsString() . "\n";
        $report .= "\n--- Selected Environment Variables ---\n";
        foreach (['APP_ENV', 'APP_DEBUG', 'APP_URL', 'APP_NAME'] as $key) {
            $report .= "{$key}: " . (getenv($key) ?: 'not set') . "\n";
        }
        return $report;
    }

    private static function buildErrorReportHtml(\Throwable $exception, array $context): string
    {
        $request = self::request();
        $timestamp = date('Y-m-d H:i:s');
        $escape = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $appName = $escape(getenv('APP_NAME') ?: 'Machinjiri');
        $environment = $escape(getenv('APP_ENV') ?: 'unknown');
        $class = $escape(get_class($exception));
        $message = $escape($exception->getMessage());
        $file = $escape($exception->getFile());
        $line = $exception->getLine();
        $code = $escape($exception->getCode());
        $trace = $escape($exception->getTraceAsString());
        $uri = $escape($request->getUri());
        $method = $escape($request->getMethod());
        $ip = $escape($request->getServerParam('REMOTE_ADDR'));
        $userAgent = $escape($request->getServerParam('HTTP_USER_AGENT'));
        $session = $escape(session_id() ?: 'none');
        $memory = sprintf(
            '%.2f MB (peak %.2f MB)',
            memory_get_usage(true) / 1024 / 1024,
            memory_get_peak_usage(true) / 1024 / 1024
        );
        $contextDetails = $escape(empty($context) ? 'No additional context was supplied.' : print_r($context, true));
        $cinnamonBackground = self::cinnamonBackgroundImage();

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{$appName} error report</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 32px 16px;
            background-color: #f8f5f1;
            background-image: url("{$cinnamonBackground}");
            background-repeat: repeat;
            background-size: 240px 240px;
            color: #26211e;
            font-family: Arial, Helvetica, sans-serif;
        }
        .email-shell { width: 100%; max-width: 720px; margin: 0 auto; }
        .container {
            overflow: hidden;
            background: #fff;
            border: 1px solid #eadbd2;
            border-radius: 16px;
            box-shadow: 0 16px 40px rgba(86, 54, 41, 0.12);
        }
        .header { padding: 28px 32px; background: #7c3422; color: #fffaf6; }
        .eyebrow { margin: 0 0 10px; color: #f1c7b1; font-size: 11px; font-weight: 700; letter-spacing: 1.5px; text-transform: uppercase; }
        h1 { margin: 0; font-size: 26px; line-height: 1.25; }
        .header-meta { margin: 10px 0 0; color: #f5ded2; font-size: 13px; }
        .content { padding: 28px 32px; }
        .intro { margin: 0 0 24px; color: #6f665f; font-size: 14px; line-height: 1.6; }
        .section { margin: 26px 0 0; }
        h2 { margin: 0 0 12px; color: #7c3422; font-size: 16px; }
        .summary { padding: 18px; background: #fbf2ed; border: 1px solid #eadbd2; border-left: 4px solid #a84d32; border-radius: 10px; }
        .exception { margin: 0 0 8px; color: #7c3422; font-size: 13px; font-weight: 700; }
        .message { margin: 0; color: #26211e; font-size: 16px; line-height: 1.55; overflow-wrap: anywhere; }
        .facts { width: 100%; border-collapse: collapse; }
        .facts td { width: 50%; padding: 12px 14px; border: 1px solid #eadbd2; vertical-align: top; }
        .label { display: block; margin-bottom: 5px; color: #6f665f; font-size: 10px; font-weight: 700; letter-spacing: 1px; text-transform: uppercase; }
        .value { color: #26211e; font-size: 13px; line-height: 1.5; overflow-wrap: anywhere; }
        .block { padding: 16px; background: #fbf8f5; border: 1px solid #eadbd2; border-radius: 10px; }
        .pre { margin: 0; color: #43342d; font-family: Consolas, Monaco, monospace; font-size: 12px; line-height: 1.6; white-space: pre-wrap; overflow-wrap: anywhere; }
        .trace { background: #28211d; border-color: #28211d; }
        .trace .pre { color: #f5f0eb; }
        .footer { padding: 18px 32px; background: #fbf8f5; border-top: 1px solid #eadbd2; color: #6f665f; font-size: 11px; line-height: 1.5; }
        @media only screen and (max-width: 520px) {
            body { padding: 12px 8px; }
            .header, .content { padding: 22px 18px; }
            .footer { padding: 16px 18px; }
            h1 { font-size: 22px; }
            .facts td { display: block; width: 100%; }
        }
    </style>
</head>
<body>
<div class="email-shell">
    <div class="container">
        <div class="header">
            <p class="eyebrow">{$appName} | Error notification</p>
            <h1>Application error report</h1>
            <p class="header-meta">{$timestamp} &nbsp;|&nbsp; Environment: {$environment}</p>
        </div>
        <div class="content">
            <p class="intro">An exception was recorded by the application. Review the summary and diagnostic details below to investigate the failure.</p>

            <div class="summary">
                <p class="exception">{$class}</p>
                <p class="message">{$message}</p>
            </div>

            <div class="section">
                <h2>Exception details</h2>
                <table class="facts" role="presentation">
                    <tr>
                        <td><span class="label">Source file</span><span class="value">{$file}</span></td>
                        <td><span class="label">Line</span><span class="value">{$line}</span></td>
                    </tr>
                    <tr>
                        <td><span class="label">Error code</span><span class="value">{$code}</span></td>
                        <td><span class="label">Occurred at</span><span class="value">{$timestamp}</span></td>
                    </tr>
                </table>
            </div>

            <div class="section">
                <h2>Request details</h2>
                <table class="facts" role="presentation">
                    <tr>
                        <td><span class="label">Request</span><span class="value">{$method} {$uri}</span></td>
                        <td><span class="label">Client IP</span><span class="value">{$ip}</span></td>
                    </tr>
                    <tr>
                        <td><span class="label">User agent</span><span class="value">{$userAgent}</span></td>
                        <td><span class="label">Session</span><span class="value">{$session}</span></td>
                    </tr>
                    <tr>
                        <td><span class="label">Memory usage</span><span class="value">{$memory}</span></td>
                        <td><span class="label">Environment</span><span class="value">{$environment}</span></td>
                    </tr>
                </table>
            </div>

            <div class="section">
                <h2>Additional context</h2>
                <div class="block"><pre class="pre">{$contextDetails}</pre></div>
            </div>

            <div class="section">
                <h2>Stack trace</h2>
                <div class="block trace"><pre class="pre">{$trace}</pre></div>
            </div>
        </div>
        <div class="footer">This is an automated error notification from {$appName}. Please investigate the exception and its request context.</div>
    </div>
</div>
</body>
</html>
HTML;
    }

    private static function cinnamonBackgroundImage(): string
    {
        $svg = <<<'SVG'
<svg xmlns="http://www.w3.org/2000/svg" width="240" height="240" viewBox="0 0 240 240">
<g transform="rotate(-35 120 120)" fill="#a84d32" fill-opacity=".055" stroke="#7c3422" stroke-opacity=".07" stroke-width="2">
<rect x="35" y="73" width="170" height="24" rx="12"/>
<path d="M184 74v22m-139-20v18m18-21v24m19-24v24m19-24v24m19-24v24m19-24v24"/>
<rect x="62" y="116" width="125" height="19" rx="9.5"/>
<path d="M168 117v17m-88-18v19m20-19v19m20-19v19m20-19v19"/>
</g>
</svg>
SVG;

        return 'data:image/svg+xml,' . rawurlencode($svg);
    }

    private static function notifyAboutError(\Throwable $exception, array $context): void
    {
        self::$eventListener?->trigger('error.notification', [
            'exception' => $exception,
            'level'     => ErrorLogger::getErrorLevel($exception),
            'timestamp' => time(),
        ]);
    }

    private static function request(): HttpRequest
    {
        return ErrorHandler::httpRequest();
    }
}