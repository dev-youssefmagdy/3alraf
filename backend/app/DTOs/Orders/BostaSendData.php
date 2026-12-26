<?php

namespace App\DTOs\Orders;

use App\Http\Requests\Admin\BostaShipmentRequest;

/** What a person chose in the "send to Bosta" window. Name, phone, address and amount always come from the order itself. */
final readonly class BostaSendData
{
    /** @param int $checkedTry sent_at of the unclear try after which the person looked in Bosta and found no delivery, 0 = not checked */
    public function __construct(public string $districtId, public string $size, public ?string $note = null, public int $checkedTry = 0) {}

    public static function fromRequest(BostaShipmentRequest $r): self
    {
        return new self($r->validated('district_id'), $r->validated('size'), $r->validated('courier_note'), $r->integer('checked'));
    }
}
