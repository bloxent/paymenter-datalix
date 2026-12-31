<?php

namespace Paymenter\Extensions\Servers\Datalix;

use Exception;

/** No clear answer. What was asked for may have happened, so it is looked up before anything is paid again. */
final class Unsure extends Exception {}
