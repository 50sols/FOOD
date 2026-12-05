<?php

namespace App\Services\Arkan;

use InvalidArgumentException;

final class ArkanSourceCatalog
{
    // Untrusted Connector responses and admin input cannot add source tables or columns.
    private const COLUMNS = [
        'wh_Customers' => ['ID', 'Name_Ar', 'Name_En', 'Code', 'Mobile', 'Phone1', 'email',
            'Address', 'Address2', 'StreetName', 'CityID', 'RegionID', 'DistrictID', 'Latitude',
            'Longitude', 'PriceID', 'CreditLimit', 'SalesRepId', 'Status', 'Inactive'],
        'wh_Items' => ['ID', 'Name_Ar', 'Name_En', 'Code', 'Notes', 'Status', 'Inactive',
            'ItemGroupId', 'ItemSubGroupId', 'Pkg1Qty', 'Pkg2Qty', 'Pkg3Qty',
            'Pkg4Qty', 'Pkg5Qty', 'Pkg1Name', 'Pkg2Name', 'Pkg3Name',
            'Pkg4Name', 'Pkg5Name', 'Pkg1Price1', 'Pkg1Price2', 'Pkg1Price3',
            'Pkg1Price4', 'Pkg1Price5', 'Pkg2Price1', 'Pkg2Price2',
            'Pkg2Price3', 'Pkg2Price4', 'Pkg2Price5', 'Pkg3Price1', 'Pkg3Price2',
            'Pkg3Price3', 'Pkg3Price4', 'Pkg3Price5', 'Pkg4Price1', 'Pkg4Price2',
            'Pkg4Price3', 'Pkg4Price4', 'Pkg4Price5', 'Pkg5Price1', 'Pkg5Price2',
            'Pkg5Price3', 'Pkg5Price4', 'Pkg5Price5'],
        'wh_SalesReps' => ['ID', 'Name_Ar', 'Name_En', 'Name', 'Code', 'Mobile',
            'Phone1', 'Status', 'Inactive'],
        'wh_PriceTypes' => ['ID', 'Name_Ar', 'Name_En', 'Code'],
        'wh_ItemBarCodes' => ['ID', 'ItemId', 'Package', 'ItemBarCode'],
        'wh_Stores' => ['ID', 'Name_Ar', 'Name_En', 'Code'],
        'wh_TransHeader' => ['HeaderId', 'CustomerId', 'StoreId', 'SalesRepId'],
        'wh_TransDetails' => ['ID', 'HeaderId', 'ItemId'],
    ];

    /** @return list<string> */
    public static function allowedColumns(string $table): array
    {
        if (! array_key_exists($table, self::COLUMNS)) {
            throw new InvalidArgumentException('Unknown Arkan source table.');
        }

        return self::COLUMNS[$table];
    }

    /** @return list<string> */
    public static function tables(): array
    {
        return array_keys(self::COLUMNS);
    }
}
