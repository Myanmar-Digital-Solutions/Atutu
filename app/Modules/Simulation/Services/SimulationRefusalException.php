<?php

namespace App\Modules\Simulation\Services;

use RuntimeException;

/**
 * The engine declining to run, phrased as the reason rather than the failure.
 *
 * Every command catches this and prints the sentence: "the simulation is
 * disabled" is an expected answer for `sim:tick` on a production deploy, and a
 * stack trace would make it look like something broke.
 */
class SimulationRefusalException extends RuntimeException {}
