<x-mail::message>
# Hello {{ $name }}

Your payslip for {{ $period }} from {{ $organisation }} is ready. Pay date: {{ $payDate }}.

Sign in and open My payslips to read it or save a copy.

<x-mail::button :url="$url">Open my payslips</x-mail::button>

For your privacy this email does not show any amounts.
</x-mail::message>
