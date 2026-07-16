<?php
declare(strict_types=1);

namespace App\Model\Uex;

abstract class UexBaseModel
{
    /**
     * Idrata dinamicamente il modello partendo da un array associativo.
     * Solo le proprietà che esistono nella classe figlia verranno popolate.
     */
    public static function fromArray(array $data): static
    {
        $instance = new static();
        $reflection = new \ReflectionClass($instance);
        
        foreach ($data as $key => $value) {
            if (property_exists($instance, $key) && $value !== null) {
                $prop = $reflection->getProperty($key);
                $type = $prop->getType();
                
                if ($type) {
                    $allowedTypes = [];
                    if ($type instanceof \ReflectionUnionType) {
                        foreach ($type->getTypes() as $t) {
                            $allowedTypes[] = $t->getName();
                        }
                    } elseif ($type instanceof \ReflectionNamedType) {
                        $allowedTypes[] = $type->getName();
                    }
                    
                    // Adattamenti per il driver nativo PDO:
                    // 1. PDO Postgres può convertire piccoli interi (0/1) o bool sql in boolean nativi PHP
                    if (is_bool($value) && in_array('int', $allowedTypes) && !in_array('bool', $allowedTypes)) {
                        $value = $value ? 1 : 0;
                    }
                    // 2. PDO fetch_assoc usa regolarmente string per float limitando la compatibilità con un field strict float
                    elseif (is_string($value) && in_array('float', $allowedTypes) && is_numeric($value)) {
                        $value = (float)$value;
                    }
                    // 3. PDO può ritornare gli int come str ("123")
                    elseif (is_string($value) && in_array('int', $allowedTypes) && is_numeric($value) && strpos($value, '.') === false) {
                        $value = (int)$value;
                    }
                }
                
                $instance->{$key} = $value;
            }
        }
        return $instance;
    }

    /**
     * Converte l'oggetto in un array associativo
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
