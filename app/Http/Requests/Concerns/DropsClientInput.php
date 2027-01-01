<?php

namespace App\Http\Requests\Concerns;

trait DropsClientInput
{
	protected function dropClientInput(string $key): void
	{
		foreach ([$this->query, $this->request, $this->getInputSource(), $this->files] as $bag) {
			$bag->remove($key);
		}

		$this->convertedFiles = null;
	}
}
