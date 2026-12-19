<?php

namespace DreamFactory\Core\Statistics;

/** The rollup lease expired or was taken by another runner; the current transaction is abandoned. */
final class LeaseLost extends \RuntimeException
{
}
