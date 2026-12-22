<?php

namespace DreamFactory\Core\Statistics;

/**
 * A statement or connection on the statistics connection was not started because the run's time limit had passed or
 * its limit would not end in time (see Sql).
 */
final class DeadlineReached extends \RuntimeException
{
}
