<?php

declare(strict_types = 1);

namespace Propel\Runtime\Formatter;

use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\DataFetcher\DataFetcherInterface;
use Propel\Runtime\Exception\PropelException;
use RuntimeException;

/**
 * statement formatter for Propel query
 * format() returns a PDO statement
 *
 * @deprecated Use Query::fetch() to get a data fetcher
 *
 * @extends \Propel\Runtime\Formatter\AbstractFormatter<\Propel\Runtime\DataFetcher\DataFetcherInterface, \Propel\Runtime\DataFetcher\DataFetcherInterface>
 */
class StatementFormatter extends AbstractFormatter
{
    /**
     * @param \Propel\Runtime\DataFetcher\DataFetcherInterface|null $dataFetcher
     *
     * @throws \RuntimeException
     *
     * @return \Propel\Runtime\DataFetcher\DataFetcherInterface
     */
    #[\Override]
    public function format(?DataFetcherInterface $dataFetcher = null): DataFetcherInterface
    {
        if ($dataFetcher) {
            $this->setDataFetcher($dataFetcher);
        } else {
            $dataFetcher = $this->getDataFetcher();
            if (!$dataFetcher) {
                throw new RuntimeException('No data fetcher set');
            }
        }

        return $dataFetcher;
    }

    /**
     * @param \Propel\Runtime\DataFetcher\DataFetcherInterface|null $dataFetcher
     *
     * @return \Propel\Runtime\DataFetcher\DataFetcherInterface|null
     */
    #[\Override]
    public function formatOne(?DataFetcherInterface $dataFetcher = null): ?DataFetcherInterface
    {
        $dataFetcher = $this->format($dataFetcher);

        return $dataFetcher->count() > 0 ? $dataFetcher : null;
    }

    /**
     * @param \Propel\Runtime\ActiveRecord\ActiveRecordInterface|null $record
     *
     * @throws \Propel\Runtime\Exception\PropelException
     *
     * @return \Propel\Runtime\ActiveRecord\ActiveRecordInterface|array
     */
    #[\Override]
    public function formatRecord(?ActiveRecordInterface $record = null)
    {
        throw new PropelException('The Statement formatter cannot transform a record into a statement');
    }

    /**
     * @return bool
     */
    #[\Override]
    public function isObjectFormatter(): bool
    {
        return false;
    }
}
