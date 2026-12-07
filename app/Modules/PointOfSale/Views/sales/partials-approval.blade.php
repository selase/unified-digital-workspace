<label class="grid gap-1 text-xs">Manager
    <select name="approval_user_id" class="kt-input">
        <option value="">Not needed</option>
        @foreach($managers as $manager)<option value="{{ $manager->uuid }}">{{ $manager->name }}</option>@endforeach
    </select>
</label>
<label class="grid gap-1 text-xs">Manager's PIN<input name="approval_pin" type="password" inputmode="numeric" maxlength="6" autocomplete="off" class="kt-input"></label>
