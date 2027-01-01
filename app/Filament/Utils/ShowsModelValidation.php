<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Utils;

use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\ValidationException;
use ReflectionProperty;
use Throwable;

/**
 * Shows at its field what the rules of the model refuse, once the form has let it pass.
 *
 * The model names its own attributes (`name`), the form keeps them under a path (`data.name`): without this the message
 * is attached to nothing on the page and the save looks as if it did nothing. What has no field in the form is told in
 * a notification.
 *
 * @phpstan-require-extends \Livewire\Component
 */
trait ShowsModelValidation
{
    /**
     * Called by Livewire, with these argument names, for whatever a method of the page throws.
     */
    public function exceptionShowsModelValidation(Throwable $e, callable $stopPropagation): void
    {
        if (! $e instanceof ValidationException) {
            return;
        }

        $mounted = array_key_last($this->mountedActions ?? []);
        $path = $mounted === null ? 'data' : sprintf('mountedActions.%s.data', $mounted);
        $form = $mounted === null ? $this->getSchema('form') : $this->getMountedActionSchema();
        // The bag of the exception itself: Livewire copies it to the page, before or after this.
        $errors = $e->validator->errors();
        $told = [];
        $moved = false;

        foreach ($errors->messages() as $attribute => $messages) {
            // The rules of the form, and those of a property of the page, already say where they belong.
            if (self::isStateOfThePage(str($attribute)->before('.')->value())) {
                continue;
            }

            $errors->forget($attribute);
            $moved = true;

            if (! self::formShows($form, $attribute)) {
                array_push($told, ...$messages);

                continue;
            }

            foreach ($messages as $message) {
                $errors->add($path . '.' . $attribute, $message);
            }
        }

        if (! $moved) {
            return;
        }

        $this->setErrorBag(new MessageBag($errors->messages()));
        $stopPropagation();

        if ($told !== []) {
            // One row per line: Filament prints the body as sanitized HTML.
            Notification::make()
                ->danger()
                ->persistent()
                ->title(__('app.messages.saveFailed'))
                ->body(implode('<br>', array_map(e(...), $told)))
                ->send();
        }
    }

    /**
     * What the browser holds of the page: its public properties, and not what the class says of itself (`$title`, `$slug`).
     */
    private static function isStateOfThePage(string $name): bool
    {
        if (! property_exists(static::class, $name)) {
            return false;
        }

        $property = new ReflectionProperty(static::class, $name);

        return $property->isPublic() && ! $property->isStatic();
    }

    private static function formShows(?Schema $form, string $attribute): bool
    {
        return $form instanceof Schema && array_key_exists(str($attribute)->before('.')->value(), $form->getFlatFields());
    }
}
