<?php

declare(strict_types=1);

namespace WpasmPhp\Wpasm;

use WpasmPhp\Cpu\CpuFault;
use WpasmPhp\Diag\Diagnostics;
use WpasmPhp\Elf\ElfImage;
use WpasmPhp\FastCgi\Protocol;
use WpasmPhp\Linux\KernelConfig;
use WpasmPhp\Linux\Process;

/**
 * Web-server side of the emulator: maps an HTTP request to a FastCGI request, runs the
 * unmodified WPASM binary until it has answered on the virtual connection, and returns the
 * HTTP response. Static files are served directly, as a web server in front of FastCGI would.
 */
final class Gateway
{
    private const MIME = [
        'css' => 'text/css', 'js' => 'application/javascript', 'png' => 'image/png', 'gif' => 'image/gif',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'ico' => 'image/x-icon', 'svg' => 'image/svg+xml',
        'txt' => 'text/plain', 'html' => 'text/html', 'xml' => 'text/xml', 'woff' => 'font/woff', 'woff2' => 'font/woff2',
    ];

    /** @var null|\Closure(string): void */
    public ?\Closure $trace = null;
    public bool $debug = false;
    /** @var null|\Closure(\WpasmPhp\Cpu\Cpu, array<int, mixed>): void per-instruction hook (debug only) */
    public ?\Closure $cpuTracer = null;
    public ?Process $lastProcess = null;

    public function __construct(private readonly Config $config)
    {
    }

    public function handle(HttpRequest $req): HttpResult
    {
        $q = strpos($req->uri, '?');
        $path = rawurldecode($q === false ? $req->uri : substr($req->uri, 0, $q));
        $query = $q === false ? '' : substr($req->uri, $q + 1);
        if ($path === '' || $path[0] !== '/' || str_contains($path, "\0") || preg_match('#(^|/)\.\.(/|$)#', $path)) {
            return $this->plain(400, "Bad Request\n");
        }
        $script = self::scriptFor($path);
        if ($script === null) {
            return $this->staticFile($path);
        }
        return $this->runGuest($req, $script, $query);
    }

    /** SCRIPT_NAME for a request path (upstream http_server.asm rules), or null for a static file. */
    private static function scriptFor(string $path): ?string
    {
        if (str_ends_with($path, '/')) {
            return $path . 'index.php';
        }
        return str_ends_with($path, '.php') ? $path : null;
    }

    /** The FastCGI request bytes the guest receives for $req, or null for a static file. */
    public function fastCgiRequest(HttpRequest $req): ?string
    {
        $q = strpos($req->uri, '?');
        $script = self::scriptFor(rawurldecode($q === false ? $req->uri : substr($req->uri, 0, $q)));
        if ($script === null) {
            return null;
        }
        return Protocol::encodeRequest($this->params($req, $script, $q === false ? '' : substr($req->uri, $q + 1)), $req->body);
    }

    private function plain(int $status, string $body): HttpResult
    {
        return new HttpResult($status, [['Content-Type', 'text/plain']], $body, new RunStats());
    }

    private function staticFile(string $path): HttpResult
    {
        $root = realpath($this->config->docroot);
        $file = $root === false ? false : realpath($root . $path);
        if ($root === false || $file === false || !is_file($file) || !str_starts_with($file, $root . '/')) {
            return $this->plain(404, "Not Found\n");
        }
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        return new HttpResult(200, [
            ['Content-Type', self::MIME[$ext] ?? 'application/octet-stream'],
            ['Cache-Control', 'public, max-age=86400'],
        ], (string) file_get_contents($file), new RunStats());
    }

    /** @return array<string, string> */
    private function params(HttpRequest $req, string $script, string $query): array
    {
        $abs = rtrim($this->config->abspath, '/');
        $p = [
            'REQUEST_METHOD' => $req->method,
            'REQUEST_URI' => $req->uri,
            'QUERY_STRING' => $query,
            'SCRIPT_NAME' => $script,
            'SCRIPT_FILENAME' => $abs . $script,
            'DOCUMENT_ROOT' => $this->config->abspath,
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'SERVER_SOFTWARE' => 'WPASM-PHP',
            'SERVER_NAME' => $req->serverName,
            'SERVER_PORT' => (string) $req->serverPort,
            'REMOTE_ADDR' => $req->remoteAddr,
        ];
        if ($req->https) {
            $p['HTTPS'] = 'on';
        }
        foreach ($req->headers as $name => $value) {
            if ($name === 'content-type') {
                $p['CONTENT_TYPE'] = $value;
                continue;
            }
            if ($name === 'content-length' || $name === 'proxy') {
                continue; // CONTENT_LENGTH comes from the body; never forward Proxy (httpoxy)
            }
            $p['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        if ($req->body !== '' || in_array($req->method, ['POST', 'PUT'], true)) {
            $p['CONTENT_LENGTH'] = (string) strlen($req->body);
        }
        return $p;
    }

    private function runGuest(HttpRequest $req, string $script, string $query): HttpResult
    {
        $stats = new RunStats();
        $stats->emulated = true;
        $t0 = hrtime(true);
        $db = $this->config->database();
        $kc = new KernelConfig();
        $kc->mount($this->config->abspath, $this->config->docroot);
        $kc->database = $db;
        $kc->cwd = rtrim($this->config->abspath, '/') ?: '/';
        $kc->fixedTime = $this->config->fixedTime;
        if ($this->config->timeLimit > 0) {
            $kc->ioTimeout = min($kc->ioTimeout, $this->config->timeLimit);
        }
        $request = Protocol::encodeRequest($this->params($req, $script, $query), $req->body);
        $kc->trace = $this->trace;
        $kc->collectStats = $this->debug;
        $stderr = '';
        $kc->stdout = static function (string $s) use (&$stderr): void {
            $stderr .= $s;
        };
        $kc->stderr = $kc->stdout;
        $proc = new Process(ElfImage::fromFile($this->config->binary), ['wp-fcgi'], $this->config->guestEnv($db), $kc);
        $proc->cpu->debug = $this->debug || $this->cpuTracer !== null;
        $proc->cpu->tracer = $this->cpuTracer;
        $this->lastProcess = $proc;
        $t1 = hrtime(true);
        $stats->loadSeconds = ($t1 - $t0) / 1e9;
        try {
            $budget = $this->config->maxInstructions;
            $deadline = $this->config->timeLimit > 0 ? $t1 + (int) ($this->config->timeLimit * 1e9) : PHP_INT_MAX;
            // Phase 1: startup until the guest blocks in accept() with no client queued.
            // Phase 2: queue the request; the guest retries accept() after EINTR and serves it.
            foreach ([null, $request] as $connection) {
                if ($connection !== null) {
                    if ($proc->kernel->haltReason !== 'accept') {
                        break; // startup did not reach accept(): exited or hit a limit
                    }
                    $stats->startupInstructions = $proc->cpu->icount;
                    $stats->startupSeconds = (hrtime(true) - $t1) / 1e9;
                    $kc->connections[] = $connection;
                }
                while (true) {
                    // Batches of 1M instructions (~0.1 s) keep the deadline check responsive.
                    $proc->cpu->run(min($budget, 1_000_000));
                    $budget = $this->config->maxInstructions - $proc->cpu->icount;
                    if ($proc->cpu->halted || $budget <= 0 || hrtime(true) > $deadline) {
                        break;
                    }
                }
            }
        } catch (CpuFault $e) {
            $stats->haltReason = 'fault';
            $this->finishStats($stats, $proc, $t1);
            return new HttpResult(502, [['Content-Type', 'text/plain']], "Bad Gateway: the emulated guest faulted\n", $stats, $stderr . Diagnostics::faultReport($e, $proc));
        }
        $this->finishStats($stats, $proc, $t1);
        if ($proc->kernel->exitCode !== null) {
            return new HttpResult(502, [['Content-Type', 'text/plain']], "Bad Gateway: the guest exited with status {$proc->kernel->exitCode}\n", $stats, $stderr);
        }
        if (!$proc->cpu->halted || $stats->startupInstructions === 0) {
            $stats->haltReason = 'limit';
            return new HttpResult(504, [['Content-Type', 'text/plain']], "Gateway Timeout: guest instruction or time limit reached\n", $stats, $stderr);
        }
        $conn = $proc->kernel->accepted[0] ?? null;
        $fcgi = Protocol::decodeResponse($conn?->output ?? '');
        if (!$fcgi->ended) {
            return new HttpResult(502, [['Content-Type', 'text/plain']], "Bad Gateway: incomplete FastCGI response\n", $stats, $stderr . $fcgi->stderr);
        }
        [$status, $headers, $body] = $fcgi->http();
        return new HttpResult($status, $headers, $body, $stats, $stderr . $fcgi->stderr);
    }

    private function finishStats(RunStats $stats, Process $proc, int $t1): void
    {
        $stats->runSeconds = (hrtime(true) - $t1) / 1e9;
        $stats->instructions = $proc->cpu->icount;
        $stats->dbWaitSeconds = $proc->kernel->dbWaitSeconds();
        $stats->peakMemory = memory_get_peak_usage();
        $stats->guestResidentBytes = $proc->mem->residentBytes();
        $stats->haltReason = $proc->kernel->haltReason;
    }
}
