<?php

declare(strict_types=1);

namespace RoundlyConsulting\Connections\Actions;

use RoundlyConsulting\Connections\Actions\Concerns\DispatchesConnectionEvents;
use RoundlyConsulting\Connections\Actions\Concerns\GuardsStatusTransitions;
use RoundlyConsulting\Connections\Actions\Concerns\ResolvesConnections;
use RoundlyConsulting\Connections\Contracts\Connectable;
use RoundlyConsulting\Connections\Enums\ConnectionStatus;
use RoundlyConsulting\Connections\Events\ConnectionBlocked;
use RoundlyConsulting\Connections\Exceptions\ConnectionNotFound;
use RoundlyConsulting\Connections\Exceptions\InvalidStatusTransition;
use RoundlyConsulting\Connections\Models\Connection;

final readonly class BlockConnection
{
    use DispatchesConnectionEvents;
    use GuardsStatusTransitions;
    use ResolvesConnections;

    /**
     * Move a connection to the blocked state. A no-op (no event) when the
     * connection is already blocked.
     *
     * @throws ConnectionNotFound
     * @throws InvalidStatusTransition
     */
    public function execute(Connectable $connector, Connectable $connectable): Connection
    {
        // Read under the row lock and written in the same transaction: of two concurrent calls,
        // the second sees the first's write and changes nothing (no second event).
        try {
            /** @var array{Connection, bool} $written */
            $written = $this->database()->transaction(function () use ($connector, $connectable): array {
                $connection = $this->lockLive($connector, $connectable)
                    ?? throw ConnectionNotFound::between($connector, $connectable);

                if ($connection->isBlocked()) {
                    return [$connection, false];
                }

                $this->guardTransition($connection->status, ConnectionStatus::Blocked);

                $connection->update(['status' => ConnectionStatus::Blocked]);

                return [$connection, true];
            });
        } finally {
            $this->invalidateCache($connector, $connectable);
        }

        [$connection, $changed] = $written;

        if ($changed) {
            $this->dispatch(new ConnectionBlocked($connection));
        }

        return $connection;
    }
}
