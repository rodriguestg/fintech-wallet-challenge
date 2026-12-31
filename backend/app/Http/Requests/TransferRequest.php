<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TransferRequest extends FormRequest
{
    /** Maior valor que cabe em DECIMAL(15,2). */
    private const MAX_AMOUNT = '9999999999999.99';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Um número JSON chega como float. json_encode devolve a menor representação decimal que
     * identifica esse float (0.1 vira "0.1"); a conversão padrão para string arredondaria em
     * 14 dígitos e poderia esconder uma terceira casa decimal.
     */
    protected function prepareForValidation(): void
    {
        if (is_float($this->input('amount'))) {
            $this->merge(['amount' => json_encode($this->input('amount'))]);
        }
    }

    public function rules(): array
    {
        return [
            'recipient_email' => 'required|email|exists:users,email',
            'amount' => [
                'bail',
                'required',
                'numeric',
                'regex:/^-?\d+(\.\d{1,2})?$/D',
                'min:0.01',
                'max:'.self::MAX_AMOUNT,
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'recipient_email.required' => 'O email do destinatário é obrigatório.',
            'recipient_email.email' => 'O email do destinatário deve ser um endereço de email válido.',
            'recipient_email.exists' => 'O destinatário com este email não existe.',
            'amount.required' => 'Valor é obrigatório.',
            'amount.numeric' => 'Valor deve ser um número.',
            'amount.regex' => 'O valor deve ter no máximo duas casas decimais.',
            'amount.max' => 'O valor excede o limite permitido.',
            'amount.min' => 'O valor deve ser maior que zero.',
        ];
    }
}
