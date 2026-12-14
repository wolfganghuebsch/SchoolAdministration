<?php

declare(strict_types=1);

namespace SchoolAdministration\Cron;

/**
 * Runs a cron job of the plugin: an error ends the run with status "failed"
 * and one short line as result; the full trace goes to the ILIAS log only.
 */
final class CronRun
{
    /** @param callable(): \ilCronJobResult $job */
    public static function guard(string $jobId, callable $job): \ilCronJobResult
    {
        try {
            return $job();
        } catch (\Throwable $e) {
            \ilLoggerFactory::getRootLogger()->error(
                $jobId . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString()
            );
            $result = new \ilCronJobResult();
            $result->setStatus(\ilCronJobResult::STATUS_FAIL);
            $result->setMessage(self::shortError($e->getMessage()));
            return $result;
        }
    }

    /**
     * First line of an error text, without a trace (also for the long
     * "Exception: … / #0 …" texts the ILIAS cron manager stores itself).
     */
    public static function shortError(string $message, int $max = 200): string
    {
        $message = preg_replace('/^Exception: /', '', trim($message)) ?? $message;
        $message = preg_split('/\R| \/ #0 /', $message)[0] ?? '';
        $message = trim($message);
        if (mb_strlen($message) > $max) {
            $message = rtrim(mb_substr($message, 0, $max - 1)) . '…';
        }
        return $message;
    }
}
