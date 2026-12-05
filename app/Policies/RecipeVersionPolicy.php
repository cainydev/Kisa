<?php

namespace App\Policies;

/**
 * Recipe versions are an immutable history: a change publishes a new version.
 */
class RecipeVersionPolicy extends AppendOnlyPolicy {}
