<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * Which results show the passage where the searched words stand.
 */
enum PassageUse: string {

	/** All, except for posts with an excerpt that somebody has written. */
	case AUTOMATIC = 'automatic';

	/** Also these, when none of the words is in that excerpt. */
	case ALWAYS = 'always';

	/** None. They show what they would show without this plugin. */
	case NEVER = 'never';
}
