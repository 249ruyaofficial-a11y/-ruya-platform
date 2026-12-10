<?php
namespace Ruya\Http;

class RequestValidator
{
    private array $errors = [];

    public static function api(array $rules): self
    {
        $body  = file_get_contents('php://input');
        $input = $body ? (json_decode($body, true) ?? []) : [];
        $input = array_merge($_POST, $_GET, $input);
        $v     = \Validator::make($input, $rules);
        $self  = new self();
        if ($v->fails()) $self->errors = $v->errors();
        return $self;
    }

    public static function web(array $rules): self
    {
        $v    = \Validator::make(array_merge($_GET, $_POST), $rules);
        $self = new self();
        if ($v->fails()) $self->errors = $v->errors();
        return $self;
    }

    public function fails(): bool   { return !empty($this->errors); }
    public function passes(): bool  { return empty($this->errors); }
    public function errors(): array { return $this->errors; }
    public function firstError(): string
    {
        foreach ($this->errors as $e) return $e[0] ?? '';
        return '';
    }

    public function abortIfFails(): void
    {
        if (!$this->fails()) return;
        http_response_code(422);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'code'    => 422,
            'error'   => 'Validation failed',
            'errors'  => $this->errors,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
