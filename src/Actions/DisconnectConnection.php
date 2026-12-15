<?php

declare(strict_types=1);

namespace RoundlyConsulting\Connections\Actions;

use RoundlyConsulting\Connections\Actions\Concerns\DispatchesConnectionEvents;
use RoundlyConsulting\Connections\Actions\Concerns\ResolvesConnections;
use RoundlyConsulting\Connections\Contracts\Connectable;
use RoundlyConsulting\Connections\Events\ConnectionRemoved;
use RoundlyConsulting\Connections\Exceptions\ConnectionNotFound;
use RoundlyConsulting\Connections\Models\Connection;

final readonly class DisconnectConnection
{
    use DispatchesConnectionEvents;
    use ResolvesConnections;

    /**
     * Soft-delete the connection between two models.
     *
     * @throws ConnectionNotFound
     */
    public function execute(Connectable $connector, Connectable $connectable): void
    {
        // Read under the row lock and trashed in the same transaction: of two concurrent calls,
        // the second finds nothing to remove (no second event).
        try {
            /** @var Connection $connection */
            $connection = $this->database()->transaction(function () use ($connector, $connectable): Connection {
                $connection = $this->lockLive($connector, $connectable)
                    ?? throw ConnectionNotFound::between($connector, $connectable);

                $connection->delete();

                return $connection;
            });
        } finally {
            $this->invalidateCache($connector, $connectable);
        }

        $this->dispatch(new ConnectionRemoved($connection));
    }
}
