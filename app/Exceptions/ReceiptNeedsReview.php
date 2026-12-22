<?php

namespace App\Exceptions;

/** Oracle me transaction ban chuka ho sakta hai — auto retry duplicate bana dega, isliye manual check */
class ReceiptNeedsReview extends \RuntimeException {}