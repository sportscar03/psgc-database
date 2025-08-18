# PSGC Database

A Laravel package to import the Philippine Standard Geographic Code (PSGC) into your database with optimized structure for **regions**, **provinces**, **cities/municipalities**, and **barangays**.

## Installation

You can install the package via composer:

```bash
composer require sportscar03/psgc-database:dev-main
```

You can publish the config file with:

```bash
php artisan vendor:publish --tag="psgc-database-config"
```

This will create a config file:

```php
<?php
return [
    'source' => public_path('psgc/latest.xlsx'),
];
```

---

## Usage

### Step 1: Publish and run the migrations

```bash
php artisan vendor:publish --tag="psgc-database-migrations"
php artisan migrate
```

### Step 2: Download the latest PSGC data

```bash
php artisan psgc-db:download
```

This will download the latest PSGC Excel file and save it to your `storage/public` directory.

### Step 3: Convert the Excel file into tables

```bash
php artisan psgc-db:convert
```

This will parse the Excel file and insert the data into the following tables:

- `regions`
- `provinces`
- `cities`
- `barangays`

## License

This package is open-sourced software licensed under the [MIT license](LICENSE).
