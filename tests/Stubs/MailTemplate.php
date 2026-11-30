<?php

declare(strict_types=1);

namespace WHMCS\Mail;

/**
 * Stub mínimo do modelo de e-mail do WHMCS para uso em testes.
 * Template::$existing é o que a consulta encontra; Template::$saved recebe cada save().
 */
class Template
{
    public static ?Template $existing = null;

    /** @var array<int, Template> */
    public static array $saved = [];

    public $type;
    public $name;
    public $subject;
    public $message;
    public $attachments;
    public $fromName;
    public $fromEmail;
    public $disabled;
    public $custom;
    public $language;
    public $copyTo;
    public $plaintext;

    public static function reset(): void
    {
        self::$existing = null;
        self::$saved = [];
    }

    public static function where(...$args): TemplateQueryStub
    {
        return new TemplateQueryStub();
    }

    public function save(): bool
    {
        self::$saved[] = clone $this;
        return true;
    }
}

final class TemplateQueryStub
{
    public function where(...$args): self
    {
        if (isset($args[0]) && $args[0] instanceof \Closure) {
            $args[0]($this);
        }

        return $this;
    }

    public function whereNull(...$args): self
    {
        return $this;
    }

    public function orWhere(...$args): self
    {
        return $this;
    }

    public function first(): ?Template
    {
        return Template::$existing;
    }
}
