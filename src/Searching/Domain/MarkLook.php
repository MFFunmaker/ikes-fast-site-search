<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * How a marked word looks. In each of them it is bolder too, because not everybody sees colors.
 */
enum MarkLook: string {

	case COLOR = 'color';
	case LINE  = 'line';
	case BOLD  = 'bold';
}
