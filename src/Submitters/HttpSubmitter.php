<?php

namespace EduLazaro\IndexNow\Submitters;

use EduLazaro\IndexNow\Contracts\Submitter;
use EduLazaro\IndexNow\Exceptions\RetryableSubmissionException;
use EduLazaro\IndexNow\KeyRepository;
use EduLazaro\IndexNow\SubmissionResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class HttpSubmitter implements Submitter
{
    /**
     * Create the transport.
     *
     * @param KeyRepository $keys
     * @param string $endpoint
     * @param int $timeout
     * @return void
     */
    public function __construct(
        protected KeyRepository $keys,
        protected string $endpoint = 'https://api.indexnow.org/indexnow',
        protected int $timeout = 10,
    ) {
    }

    /**
     * Send one batch of same host URLs to the endpoint.
     *
     * @param string $host
     * @param list<string> $urls
     * @return SubmissionResult
     */
    public function submit(string $host, array $urls): SubmissionResult
    {
        $urls = array_values($urls);

        if ($urls === []) {
            return SubmissionResult::skipped($host, $urls, 'Nothing to submit.');
        }

        $key = $this->keys->forHost($host);

        if (! $key) {
            return SubmissionResult::skipped($host, $urls, "No IndexNow key is configured for host [{$host}].");
        }

        try {
            $response = count($urls) === 1
                ? $this->submitOne($host, $urls[0], $key)
                : $this->submitMany($host, $urls, $key);
        } catch (ConnectionException $exception) {
            throw new RetryableSubmissionException(
                'Could not reach the IndexNow endpoint: ' . $exception->getMessage(),
                $host,
                $urls,
            );
        }

        return $this->interpret($host, $urls, $response, $key);
    }

    /**
     * A lone URL goes as a GET, which the protocol allows.
     *
     * @param string $host
     * @param string $url
     * @param string $key
     * @return Response
     */
    protected function submitOne(string $host, string $url, string $key): Response
    {
        return Http::timeout($this->timeout)
            ->acceptJson()
            ->get($this->endpoint, array_filter([
                'url' => $url,
                'key' => $key,
                'keyLocation' => $this->keys->explicitLocation(),
            ]));
    }

    /**
     * Several URLs go as one JSON POST.
     *
     * @param string $host
     * @param list<string> $urls
     * @param string $key
     * @return Response
     */
    protected function submitMany(string $host, array $urls, string $key): Response
    {
        return Http::timeout($this->timeout)
            ->acceptJson()
            ->withHeaders(['Content-Type' => 'application/json; charset=utf-8'])
            ->post($this->endpoint, array_filter([
                'host' => $host,
                'key' => $key,
                'keyLocation' => $this->keys->explicitLocation(),
                'urlList' => $urls,
            ]));
    }

    /**
     * The status codes carry the whole diagnosis, and the useless ones are the
     * ones people misread: 202 is a success with the key still being verified,
     * and 403 almost always means the key file is not publicly readable.
     *
     * @param string $host
     * @param list<string> $urls
     * @param Response $response
     * @param string $key
     * @return SubmissionResult
     */
    protected function interpret(string $host, array $urls, Response $response, string $key): SubmissionResult
    {
        $status = $response->status();

        return match (true) {
            $status === 200 => SubmissionResult::success($host, $urls, $status, 'Submitted.'),

            $status === 202 => SubmissionResult::success(
                $host,
                $urls,
                $status,
                'Accepted. The key is still being verified, which is normal the first time.',
            ),

            $status === 400 => SubmissionResult::failure(
                $host,
                $urls,
                $status,
                'Bad request: a URL is malformed or the payload was rejected.',
            ),

            $status === 403 => SubmissionResult::failure(
                $host,
                $urls,
                $status,
                sprintf(
                    'Key rejected. It must be readable at %s and contain exactly [%s]. Run `php artisan indexnow:verify` to check.',
                    $this->keys->locationFor($host) ?? 'the configured key location',
                    $key,
                ),
            ),

            $status === 422 => SubmissionResult::failure(
                $host,
                $urls,
                $status,
                "The submitted URLs do not all belong to [{$host}], or the key does not match that host.",
            ),

            $status === 429 => throw new RetryableSubmissionException(
                'Rate limited by the IndexNow endpoint.',
                $host,
                $urls,
                $this->retryAfter($response),
            ),

            $status >= 500 => throw new RetryableSubmissionException(
                "The IndexNow endpoint answered {$status}.",
                $host,
                $urls,
            ),

            default => SubmissionResult::failure($host, $urls, $status, "Unexpected response: {$status}."),
        };
    }

    /**
     * The endpoint's own Retry-After, when it sent one.
     *
     * @param Response $response
     * @return int|null
     */
    protected function retryAfter(Response $response): ?int
    {
        $header = $response->header('Retry-After');

        return is_numeric($header) ? max((int) $header, 1) : null;
    }
}
