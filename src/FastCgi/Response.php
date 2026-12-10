<?php

declare(strict_types=1);

namespace WpasmPhp\FastCgi;

/** A decoded FastCGI response: the CGI output stream plus END_REQUEST status. */
final class Response
{
    public string $stdout = '';
    public string $stderr = '';
    public bool $ended = false;
    public int $appStatus = 0;
    public int $protocolStatus = 0;
    public int $trailingBytes = 0;

    /**
     * Splits the CGI output into status, headers and body.
     *
     * @return array{int, list<array{string, string}>, string}
     */
    public function http(): array
    {
        // The header block ends at whichever blank line comes first (CRLF or bare LF).
        $crlf = strpos($this->stdout, "\r\n\r\n");
        $lf = strpos($this->stdout, "\n\n");
        if ($crlf !== false && ($lf === false || $crlf < $lf)) {
            $sep = $crlf;
            $sepLen = 4;
        } else {
            $sep = $lf;
            $sepLen = 2;
        }
        if ($sep === false) {
            return [200, [], $this->stdout];
        }
        $status = 200;
        $headers = [];
        foreach (preg_split('/\r?\n/', substr($this->stdout, 0, $sep)) ?: [] as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $name = trim(substr($line, 0, $colon));
            $value = trim(substr($line, $colon + 1));
            if (strcasecmp($name, 'Status') === 0) {
                $status = (int) $value;
                continue;
            }
            $headers[] = [$name, $value];
        }
        return [$status, $headers, (string) substr($this->stdout, $sep + $sepLen)];
    }
}
