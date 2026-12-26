<?php

namespace App\DTOs\Orders;

use App\Http\Requests\Admin\BostaShipmentRequest;

/** What a person chose in the "send to Bosta" window. Name, phone, address and amount always come from the order itself. */
final readonly class BostaSendData
{
    /** @param bool $checkedBosta the person looked in Bosta and found no delivery for this order (needed after an unclear answer) */
    public function __construct(public string $districtId, public string $size, public ?string $note = null, public bool $checkedBosta = false) {}

    public static function fromRequest(BostaShipmentRequest $r): self
    {
        return new self($r->validated('district_id'), $r->validated('size'), $r->validated('courier_note'), $r->boolean('checked'));
    }
}
