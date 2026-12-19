<?php

namespace DreamFactory\Core\Statistics;

/** A statement on the statistics connection was not started because the run's time limit had passed (see Sql). */
final class DeadlineReached extends \RuntimeException
{
}
