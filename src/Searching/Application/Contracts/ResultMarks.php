<?php

namespace IkesFastSiteSearch\Searching\Application\Contracts;

/**
 * What the results of the current site show of a text, and how the searched words are marked in it, as its owner wants it.
 *
 * These choices are written as an array with
 *
 *     on       whether words are marked
 *     look     one of LOOKS: a color behind the word, a line under it, or only bold
 *     color    such as "#ffcf5c", or "auto" for the one that suits the theme's text
 *     passage  one of PASSAGES: the passage with the words unless somebody has written an excerpt, always, or never
 */
interface ResultMarks {

	public const array LOOKS = array( 'color', 'line', 'bold' );

	public const array PASSAGES = array( 'automatic', 'always', 'never' );

	/**
	 * @return array{on: bool, look: string, color: string, passage: string}
	 */
	public function current(): array;

	/**
	 * @param array{on: bool, look: string, color: string, passage: string} $choices
	 */
	public function save( array $choices ): void;

	/**
	 * The CSS for each look, so that a change can be seen before it is saved.
	 *
	 * @return array<string, array{auto: string, own: string}> By look. In "own", "{color}" stands for the color, and "{text}" for
	 *     black or white, whichever can be read better on it.
	 */
	public function styles(): array;

	/**
	 * Where the site's own page of results is for who works on the settings right now: always with marks, and kept by nobody. It
	 * has no words yet, and no choice which results show a passage. For everybody else it is an ordinary page of results.
	 *
	 * @return array{url: string, words: string, passage: string} And the names of the parameters for these two.
	 */
	public function page(): array;
}
