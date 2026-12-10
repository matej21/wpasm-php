<?php

declare(strict_types=1);

namespace WpasmPhp\Wasm;

use WP_MySQL_Proxy\Incomplete_Input_Exception;
use WP_MySQL_Proxy\MySQL_Session;
use WpasmPhp\Linux\Errno;
use WpasmPhp\Linux\Fd\FileDescription;

/**
 * The guest's end of an in-process MySQL connection: bytes the guest writes go to a MySQL
 * wire-protocol session (Playground's mysql-proxy), its responses are what the guest reads.
 */
final class MysqlShimFd extends FileDescription
{
    private string $out;

    public function __construct(private readonly MySQL_Session $session)
    {
        $this->out = $session->get_initial_handshake();
    }

    public function read(int $len): string|int
    {
        if ($this->out === '') {
            // Nothing will ever arrive: the server answers synchronously inside write().
            return $this->session->is_closed() ? '' : -Errno::ETIMEDOUT;
        }
        $data = substr($this->out, 0, $len);
        $this->out = substr($this->out, strlen($data));
        return $data;
    }

    public function write(string $data): int
    {
        if ($this->session->is_closed()) {
            return -Errno::EPIPE;
        }
        $chunk = $data;
        // One message per receive_bytes() call; keep going while whole messages are buffered.
        do {
            try {
                $this->out .= $this->session->receive_bytes($chunk) ?? '';
            } catch (Incomplete_Input_Exception) {
                break;
            }
            $chunk = '';
        } while ($this->session->has_buffered_data() && !$this->session->is_closed());
        return strlen($data);
    }

    public function pollIn(int $timeoutMs): bool
    {
        return $this->out !== '' || $this->session->is_closed();
    }

    public function mode(): int
    {
        return 0o140777;
    }
}
