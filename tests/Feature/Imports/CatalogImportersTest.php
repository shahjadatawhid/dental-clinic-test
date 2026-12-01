<?php

use App\Actions\Imports\ImportBatches;
use App\Actions\Inventory\StockMovements;
use App\Enums\PayeeType;
use App\Enums\RoleName;
use App\Models\ImportBatch;
use App\Models\InventoryItem;
use App\Models\Lab;
use App\Models\Medicine;
use App\Models\Payee;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    $this->batches = app(ImportBatches::class);

    $this->import = function (string $importer, string $csv, array $options = []): ImportBatch {
        $batch = $this->batches->upload($importer, UploadedFile::fake()->createWithContent('list.csv', $csv));
        $this->batches->saveOptions($batch, $options);
        $this->batches->preview($batch->fresh());
        $this->batches->start($batch->fresh());

        return $batch->fresh();
    };
});

describe('procedures', function () {
    it('adds procedures with a price record, making codes from names when needed', function () {
        $batch = ($this->import)('procedures', "Treatment,Fee,Type,Code\nScaling & polishing,\"1,500\",preventive,\nRoot canal – molar,8000/-,Endodontic,\nScaling and polishing,1600,,\nExtraction,,surgery,EXT\n");

        $scaling = Procedure::query()->where('name', 'Scaling & polishing')->sole();
        $rct = Procedure::query()->where('name', 'Root canal – molar')->sole();
        expect($batch->only(['created_count', 'skipped_count', 'failed_count']))->toBe(['created_count' => 2, 'skipped_count' => 1, 'failed_count' => 1])
            ->and($scaling->code)->toBe('SCALING-POLISHING')
            ->and($scaling->default_price)->toBe('1500.00')
            ->and($scaling->category->value)->toBe('preventive')
            ->and($scaling->prices()->count())->toBe(1)
            ->and($rct->code)->toBe('ROOT-CANAL-MOLAR')
            ->and($rct->category->value)->toBe('endodontic');
    });

    it('never changes the price of a procedure already listed', function () {
        ($this->import)('procedures', "Procedure,Price\nX-ray,300\n");
        $again = ($this->import)('procedures', "Procedure,Price\nX-RAY,350\n");

        expect($again->skipped_count)->toBe(1)
            ->and(Procedure::query()->sole()->default_price)->toBe('300.00');
    });
});

describe('medicines', function () {
    it('reads forms and routes as prescriptions write them and skips what is listed', function () {
        Medicine::query()->create(['generic_name' => 'Paracetamol', 'strength' => '500 mg', 'form' => 'tablet']);

        $batch = ($this->import)('medicines', "Generic,Brand,Strength,Form,Route,Company\nAmoxicillin,,500 mg,Cap,PO,Square\nparacetamol,,500mg,TAB.,,\nMetronidazole,,400 mg,potion,,\n");

        expect($batch->only(['created_count', 'skipped_count', 'failed_count']))->toBe(['created_count' => 1, 'skipped_count' => 1, 'failed_count' => 1])
            ->and(Medicine::query()->where('generic_name', 'Amoxicillin')->sole()->label())->toBe('Cap. Amoxicillin 500 mg')
            ->and(Medicine::query()->where('generic_name', 'Amoxicillin')->sole()->manufacturer)->toBe('Square');
    });
});

describe('labs and payees', function () {
    it('adds each lab with a payee for its bills, once', function () {
        $batch = ($this->import)('labs', "Lab name,Contact,Phone\nSmile Dental Lab,Mr. Karim,01711000040\nSMILE DENTAL LAB.,,\n");

        $lab = Lab::query()->sole();
        expect($batch->created_count)->toBe(1)
            ->and($batch->skipped_count)->toBe(1)
            ->and($lab->payee->type)->toBe(PayeeType::Lab)
            ->and($lab->contact_person)->toBe('Mr. Karim');
    });

    it('adds suppliers and other payees, supplier when the type is blank', function () {
        $batch = ($this->import)('payees', "Supplier,Type,Phone\nDhaka Dental Supply,,029100000\nDESCO,utility,\n");

        expect($batch->created_count)->toBe(2)
            ->and(Payee::query()->where('name', 'Dhaka Dental Supply')->sole()->type)->toBe(PayeeType::Supplier)
            ->and(Payee::query()->where('name', 'DESCO')->sole()->type)->toBe(PayeeType::Utility);
    });

    it('undoes a lab nobody has used by taking it and its payee out of use', function () {
        $batch = ($this->import)('labs', "Lab\nPearl Lab\n");

        $this->batches->revert($batch, 'Not our lab');

        expect(Lab::query()->sole()->is_active)->toBeFalse()
            ->and(Lab::query()->sole()->payee->is_active)->toBeFalse();
    });
});

describe('stock items', function () {
    beforeEach(fn () => $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create()));

    it('adds items and receives the quantity on hand as opening stock', function () {
        $batch = ($this->import)('stock-items', "Item,Category,Unit,Qty,Cost,Expiry,Reorder\nNitrile gloves (M),ppe,box,20,450,,10\nLidocaine 2%,anaesthetic,cartridge,30,35,30/06/2027,\nCotton rolls,,,0,,,\n");

        $gloves = InventoryItem::query()->where('name', 'Nitrile gloves (M)')->sole();
        $cotton = InventoryItem::query()->where('name', 'Cotton rolls')->sole();
        expect($batch->created_count)->toBe(3)
            ->and((float) $gloves->qty_on_hand)->toBe(20.0)
            ->and($gloves->batches()->sole()->unit_cost)->toBe('450.00')
            ->and($gloves->movements()->sole()->reason)->toBe('Opening stock (imported)')
            ->and(InventoryItem::query()->where('name', 'Lidocaine 2%')->sole()->batches()->sole()->expiry_on->toDateString())->toBe('2027-06-30')
            ->and($cotton->category->value)->toBe('other')
            ->and($cotton->unit)->toBe('piece')
            ->and((float) $cotton->qty_on_hand)->toBe(0.0);
    });

    it('never adds stock twice when the list is imported again', function () {
        ($this->import)('stock-items', "Item,Qty\nBibs,100\n");
        $again = ($this->import)('stock-items', "Item,Qty\nbibs,100\n");

        expect($again->skipped_count)->toBe(1)
            ->and((float) InventoryItem::query()->sole()->qty_on_hand)->toBe(100.0);
    });

    it('takes the opening stock back out on undo, unless the item has been used', function () {
        $batch = ($this->import)('stock-items', "Item,Qty\nBibs,100\nMasks,50\n");
        app(StockMovements::class)->use(InventoryItem::query()->where('name', 'Masks')->sole(), '5');

        expect($this->batches->revert($batch, 'Counted wrong'))->toMatchArray(['undone' => 1, 'kept' => 1])
            ->and((float) InventoryItem::query()->where('name', 'Bibs')->sole()->qty_on_hand)->toBe(0.0)
            ->and(InventoryItem::query()->where('name', 'Bibs')->sole()->is_active)->toBeFalse()
            ->and((float) InventoryItem::query()->where('name', 'Masks')->sole()->qty_on_hand)->toBe(45.0);
    });

    it('needs the right to record stock to bring in quantities', function () {
        $user = User::factory()->create();
        $user->givePermissionTo(['imports.run', 'inventory.manage']);
        $this->actingAs($user);

        $batch = $this->batches->upload('stock-items', UploadedFile::fake()->createWithContent('list.csv', "Item,Qty\nBibs,100\nMasks,\n"));
        $report = $this->batches->preview($batch);

        expect($report['new'])->toBe(1)
            ->and($report['errors'][0]['messages'])->toBe(['Adding stock needs the right to record stock movements.']);
    });
});
