<?php

declare(strict_types=1);
    class myHomeControlConfigurator extends IPSModule
    {
        public const GUID_MAP = [
            'PTMSwitchModule' => '{40C99CC9-EC04-49C8-BB9B-73E21B6FA265}',
            'PTMSwitchModule-5' => '{40C99CC9-EC04-49C8-BB9B-73E21B6FA265}',
            'Switch_1' => '{FD46DA33-724B-489E-A931-C00BFD0166C9}',
            'Switch_1-5' => '{FD46DA33-724B-489E-A931-C00BFD0166C9}',
            'Switch_1-7' => '{FD46DA33-724B-489E-A931-C00BFD0166C9}',
            'Dimmer_1' => '{48909406-A2B9-4990-934F-28B9A80CD079}',
            'Dimmer_1-7' => '{48909406-A2B9-4990-934F-28B9A80CD079}',
            'Jalousie_1' =>  '{1463CAE7-C7D5-4623-8539-DD7ADA6E92A9}',
            'WindowContact' => '{432FF87E-4497-48D6-8ED9-EE7104D50001}',
            'WindowContact-6' => '{432FF87E-4497-48D6-8ED9-EE7104D50001}',
            'RoomTemperatureControl' => '{432FF87E-4497-48D6-8ED9-EE7104A51003}',
            'RoomTemperatureControl-7' => '{432FF87E-4497-48D6-8ED9-EE7104A51006}',
            'TemperatureHumidity' => '{432FF87E-4497-48D6-8ED9-EE7104A50402}',
            'TemperatureHumidity-7' => '{432FF87E-4497-48D6-8ED9-EE7104A50402}',
            'PIR-5' => '{432FF87E-4497-48D6-8ED9-EE7104F60201}',
            'PIR-7' => '{432FF87E-4497-48D6-8ED9-EE7104A50703}',
            'WindowHandle' => '{1C8D7E80-3ED1-4117-BB53-9C5F61B1BEF3}',
            'WindowHandle-7' => '{1F3E63B6-F354-44FF-98DE-BEB63F36310C}',
            'Brightness' => '{AF827EB8-08A3-434D-9690-424AFF06C698}',
            'Brightness-7' => '{AF827EB8-08A3-434D-9690-424AFF06C698}',
            'EnergyMeter' => '{432FF87E-4497-48D6-8ED9-EE7104A51201}',
            'EnergyMeter-7' => '{432FF87E-4497-48D6-8ED9-EE7104A51201}',
            'SmokeAlarm-5' => '{8D42EFEE-119C-4CA8-BED2-66D18921749E}',
            'SmokeAlarm-7' => '{D2F0769E-0BF7-804A-7982-22292DB7C268}',
            'Valve_1' => '{7C25F5A6-ED34-4FB4-8A6D-D49DFE636CDC}',
            'WeatherStation-7' => '{9E4572C0-C306-4F00-B536-E75B4950F094}',
        ];
        public function Create()
        {
            //Never delete this line!
            parent::Create();

            $this->RegisterPropertyString('ImportFile', '');
        }

        public function Destroy()
        {
            //Never delete this line!
            parent::Destroy();
        }

        public function ApplyChanges()
        {
            //Never delete this line!
            parent::ApplyChanges();

            // We are not interested in any telegrams. We only need the connection to the gateway
            $this->SetReceiveDataFilter('^$');

            if ($this->ReadPropertyString('ImportFile') != '') {
                $this->UIImport($this->ReadPropertyString('ImportFile'));
            }
        }

        public function ReceiveData($JSONString)
        {
            // Nothing to do. The configurator does not process any telegrams
            return '';
        }

        private function getGatewayID(): int
        {
            $gatewayID = IPS_GetInstance($this->InstanceID)['ConnectionID'];
            if ($gatewayID && IPS_InstanceExists($gatewayID)) {
                return $gatewayID;
            }
            return 0;
        }

        private function getBaseID(): string
        {
            $gatewayID = $this->getGatewayID();
            if (!$gatewayID) {
                return '';
            }
            $configuration = json_decode(IPS_GetConfiguration($gatewayID), true);
            if (!isset($configuration['BaseID'])) {
                return '';
            }
            $baseID = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', strval($configuration['BaseID'])));
            if (!$baseID || (hexdec($baseID) == 0)) {
                return '';
            }
            return str_pad($baseID, 8, '0', STR_PAD_LEFT);
        }

        public function GetConfigurationForm(): string
        {
            $data = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
            if (($this->ReadPropertyString('ImportFile') != '')) {
                $analysis = $this->analyzeImport($this->ReadPropertyString('ImportFile'));
                foreach ($data['actions'] as &$action) {
                    switch ($action['name']) {
                        case 'BaseIDHint':
                            $action['caption'] = $this->getForeignHint($analysis);
                            $action['visible'] = $action['caption'] != '';
                            break;
                        case 'Configurator':
                            $action['values'] = $analysis['values'];
                            break;
                        case 'BaseIDAlert':
                            $action['popup']['items'][0]['caption'] = $this->getForeignAlert($analysis);
                            $action['visible'] = $action['popup']['items'][0]['caption'] != '';
                            break;
                    }
                }
                unset($action);
            }

            // Show a hint if we cannot get a valid BaseID from the connected gateway
            if (!$this->getGatewayID()) {
                $data['elements'][1]['caption'] = 'No EnOcean Gateway connected. Please select the EnOcean Gateway of the desired line as parent.';
                $data['elements'][1]['visible'] = true;
            } elseif (!$this->getBaseID()) {
                $data['elements'][1]['caption'] = 'The connected EnOcean Gateway has no valid BaseID configured.';
                $data['elements'][1]['visible'] = true;
            }

            return json_encode($data);
        }

        // Returns the values for the configurator and counts how many devices are on the line
        // of the connected gateway (matching) and how many are on other lines (foreign, by BaseID)
        private function analyzeImport(String $File): array
        {
            $gatewayBaseID = $this->getBaseID();
            $result = [
                'values'        => [],
                'gatewayBaseID' => $gatewayBaseID,
                'matching'      => 0,
                'foreign'       => [],
            ];
            if (strlen($File) == 0) {
                return $result;
            }

            $xml = simplexml_load_string(base64_decode($File), null, LIBXML_NOCDATA);
            $array = json_decode(json_encode($xml), true);
            if (!array_key_exists('DeviceAddresses', $array)) {
                return $result;
            }

            $configurator = [];
            $id = 1;
            foreach ($array['DeviceAddresses']['Sensor'] as $sensor) {
                $this->createDevice($configurator, $sensor['@attributes'], 'Sensor', $id, $array['DeviceAddresses']);
            }
            foreach ($array['DeviceAddresses']['Actuator'] as $actuator) {
                $this->createDevice($configurator, $actuator['@attributes'], 'Actuator', $id, $array['DeviceAddresses']);
            }

            $getBaseIDByParentID = function ($parentID) use ($configurator) {
                foreach ($configurator as $otherDevice) {
                    if (isset($otherDevice['create'])) {
                        if ($otherDevice['parent'] == $parentID && isset($otherDevice['baseID'])) {
                            return $otherDevice['baseID'];
                        }
                    }
                }
                return false;
            };

            // Try fixing missing baseIDs
            foreach ($configurator as &$device) {
                if (isset($device['address']) && !isset($device['baseID'])) {
                    $parentID = $device['parent'];
                    $baseID = false;
                    while ($parentID != 0 && $baseID === false) {
                        $baseID = $getBaseIDByParentID($parentID);
                        // Continue with the parent of the current node
                        $index = array_search($parentID, array_column($configurator, 'id'));
                        $parentID = ($index === false) ? 0 : $configurator[$index]['parent'];
                    }
                    if ($baseID !== false) {
                        $device['baseID'] = $baseID;
                    }
                }
            }
            unset($device);

            $sameLine = function ($baseID) use ($gatewayBaseID) {
                return $gatewayBaseID && ((hexdec($baseID) & 0xFFFFFF80) == (hexdec($gatewayBaseID) & 0xFFFFFF80));
            };

            // Count the devices per line, so we can tell the user why devices are missing
            foreach ($configurator as $device) {
                if (isset($device['address']) && isset($device['baseID'])) {
                    if ($sameLine($device['baseID'])) {
                        $result['matching']++;
                    } else {
                        $baseID = str_pad($device['baseID'], 8, '0', STR_PAD_LEFT);
                        $result['foreign'][$baseID] = ($result['foreign'][$baseID] ?? 0) + 1;
                    }
                }
            }
            ksort($result['foreign']);

            // Without the BaseID of the connected gateway we cannot decide which devices belong to our line
            if (!$gatewayBaseID) {
                return $result;
            }

            // Only keep devices which belong to the line of the connected gateway
            // Devices without any BaseID are not bound to a line and are always shown
            $configurator = array_values(array_filter($configurator, function ($device) use ($sameLine) {
                return !isset($device['address']) || !isset($device['baseID']) || $sameLine($device['baseID']);
            }));

            // Remove categories which do not contain any devices anymore
            do {
                $usedParents = array_column($configurator, 'parent');
                $count = count($configurator);
                $configurator = array_values(array_filter($configurator, function ($device) use ($usedParents) {
                    return isset($device['address']) || in_array($device['id'], $usedParents);
                }));
            } while ($count != count($configurator));

            $result['values'] = $configurator;
            return $result;
        }

        // Text for the label above the configurator. Empty if all devices are on the line of the gateway
        private function getForeignHint(array $analysis): string
        {
            if (!$analysis['foreign']) {
                return '';
            }
            $lines = [];
            foreach ($analysis['foreign'] as $baseID => $count) {
                $lines[] = sprintf('%s: %d', $baseID, $count);
            }
            return sprintf($this->Translate('%d devices are on a different BaseID and are not shown (%s)'), array_sum($analysis['foreign']), implode(', ', $lines));
        }

        // Text for the alert. Only set if it is unambiguous that the project belongs to another BaseID:
        // No device is on the line of the gateway and all other devices share one single BaseID
        private function getForeignAlert(array $analysis): string
        {
            if (($analysis['matching'] > 0) || (count($analysis['foreign']) != 1)) {
                return '';
            }
            $baseID = array_key_first($analysis['foreign']);
            $count = $analysis['foreign'][$baseID];
            if ($analysis['gatewayBaseID']) {
                return sprintf($this->Translate('None of the devices match the connected EnOcean Gateway. %d devices of the project are on BaseID %s, but the gateway uses BaseID %s. Please check if the correct gateway is connected.'), $count, $baseID, $analysis['gatewayBaseID']);
            }
            return sprintf($this->Translate('%d devices of the project are on BaseID %s, but there is no EnOcean Gateway with a valid BaseID connected.'), $count, $baseID);
        }

        public function UIImport($File)
        {
            $analysis = $this->analyzeImport($File);
            $this->UpdateFormField('Configurator', 'values', json_encode($analysis['values']));

            $hint = $this->getForeignHint($analysis);
            $this->UpdateFormField('BaseIDHint', 'caption', $hint);
            $this->UpdateFormField('BaseIDHint', 'visible', $hint != '');

            $alert = $this->getForeignAlert($analysis);
            $this->UpdateFormField('BaseIDAlertText', 'caption', $alert);
            $this->UpdateFormField('BaseIDAlert', 'visible', $alert != '');
        }

        private function createId($path, &$configurator, &$id)
        {
            $pathId =  $this->getID($path, $configurator);
            if ($pathId != 0) {
                return $pathId;
            } elseif (count($path) == 1) {
                $configurator[] = [
                    'name' => $path[0],
                    'id' => ++$id,
                    'parent' => 0,
                ];
                return $id;
            } else {
                $parentId = $this->createId(array_slice($path, 0, count($path) - 1), $configurator, $id);
                $configurator[] = [
                    'name' => $path[count($path) - 1],
                    'id' => ++$id,
                    'parent' => $parentId,
                ];
                return $id;
            }
        }


        private function createDevice(&$configurator, $attributes, String $type, &$id, array $allDevices)
        {
            $parenthesisCount = 0;
            $pathStr = $attributes['Ref'];
            $slashIndices = [0];
            for ($i=1; $i < strlen($pathStr) - 1; $i++) {
                $char = $pathStr[$i];
                if ($char == '(') {
                    $parenthesisCount++;
                } elseif ($char == ')') {
                    $parenthesisCount--;
                } elseif ($char == '/' && $parenthesisCount == 0 && $pathStr[$i - 1] != '/' && $pathStr[$i +1] != '/') {
                    $slashIndices[] = $i;
                }
            }
            $slashIndices[] = strlen($pathStr);
            $path = [];
            for ($i=0; $i < count($slashIndices) - 1 ; $i++) {
                $length = $slashIndices[$i + 1] - $slashIndices[$i];
                if ($i != 0) {
                    $length--;
                }
                $path[] = substr($pathStr, $i == 0 ? $slashIndices[$i] : $slashIndices[$i] + 1, $length);
            }
            $parentId = $this->createId(array_slice($path, 0, count($path) - 1), $configurator, $id);

            // Fixup SensorAddr_hex and Address_hex of the length is 9 octets
            // We may want to save this one byte for further use. 5 may mean F6, 6 may mean D5 and 7 may mean A5 as EEP main type
            $subtype = "";
            if (isset($attributes['Address_hex']) && strlen($attributes['Address_hex']) == 9) {
                $subtype = substr($attributes['Address_hex'], 0, 1);
                $attributes['Address_hex'] = substr($attributes['Address_hex'], 1);
            }
            if (isset($attributes['SensorAddr_hex']) && strlen($attributes['SensorAddr_hex']) == 9) {
                $subtype = substr($attributes['SensorAddr_hex'], 0, 1);
                $attributes['SensorAddr_hex'] = substr($attributes['SensorAddr_hex'], 1);
            }

            $subtypeToString = function($subtype) {
                switch ($subtype) {
                    case '5':
                        return 'F6-XX-XX';
                    case '6':
                        return 'D5-XX-XX';
                    case '7':
                        return 'A5-XX-XX';
                    default:
                        return $subtype;
                }
            };

            $device = [
                'address' => $attributes['Address_hex'],
                'name' => $path[count($path) - 1],
                'parent' => $parentId,
                'id' => ++$id,
                'type' => $subtype ? sprintf("%s (%s)", $attributes['Type'], $subtypeToString($subtype)) : $attributes['Type'],
                'instanceID' => 0,
            ];
            if (isset($attributes['FullAddress_hex'])) {
                $device['baseID'] = strtoupper(dechex(hexdec($attributes['FullAddress_hex']) & 0xFFFFFF80));
            }
            $typename = $subtype ? sprintf("%s-%s", $attributes['Type'], $subtype) : $attributes['Type'];
            $supported = array_key_exists($typename, self::GUID_MAP);
            switch ($type) {
                case 'Sensor':
                    if ($supported) {
                        $guid = self::GUID_MAP[$typename];
                        $device['create'] = [
                            'moduleID' => $guid,
                            'location' => array_slice($path, 0, count($path) - 1),
                            'configuration' => [
                                'DeviceID' => $attributes['Address_hex'],
                            ],
                        ];
                        $device['instanceID'] = $this->searchDevice($attributes['Address_hex'], $guid);
                    }
                    break;

                case 'Actuator':
                    if ($supported) {
                        $guid = self::GUID_MAP[$typename];
                        $create = [
                            'moduleID' => $guid,
                            'location' => array_slice($path, 0, count($path) - 1),
                            'configuration' => [
                                'DeviceID' => intval($attributes['Address']),
                            ],
                        ];
                        if ($guid == '{1463CAE7-C7D5-4623-8539-DD7ADA6E92A9}' /*Eltako Shutter*/) {
                            $create['configuration']['EmulateStatus'] = false; /* Interferes with ShutterControl */
                        }
                        // FIXME: We may only need to set this if $subtype is 7
                        if ($guid == '{FD46DA33-724B-489E-A931-C00BFD0166C9}' /*Eltako Switch*/) {
                            $create['configuration']['Mode'] = 1; /* A5-38-08 */
                        }
                        if ($guid == '{7C25F5A6-ED34-4FB4-8A6D-D49DFE636CDC}' /*Eltako FHK14*/) {
                            $create['configuration']['Mode'] = 2; /* GFVS */

                            // MyHomeControl is not setting the SensorAddr* for those devices
                            // Workaround this issue manually
                            $create['configuration']['ReturnID'] = sprintf("%08X", $attributes['Address']);

                            // If we want find a matching RoomTemperatureControl device
                            // we can set the Mode to 3 (GFVS with SR0x) and set the ThermostatID accordingly
                            $thermostatId = false;
                            foreach($allDevices['Sensor'] as $sensor) {
                                if ($sensor['@attributes']['Type'] == "RoomTemperatureControl") {
                                    // Remove the last segment after the final slash
                                    $ref1 = substr($sensor['@attributes']['Ref'], 0, strrpos($sensor['@attributes']['Ref'], '/'));
                                    $ref2 = substr($attributes['Ref'], 0, strrpos($attributes['Ref'], '/'));
                                    if ($ref1 == $ref2) {
                                        $thermostatId = $sensor['@attributes']['Address'];
                                        break;
                                    }
                                }
                            }
                            if ($thermostatId) {
                                $create['configuration']['Mode'] = 3; /* GFVS with SR0x */
                                $create['configuration']['ThermostatID'] = sprintf("%08X", $thermostatId);
                            }
                        }
                        $device['instanceID'] = $this->searchDevice(intval($attributes['Address']), $guid);
                        if (array_key_exists('SensorAddr_hex', $attributes)) {
                            $returnID = $attributes['SensorAddr_hex'];
                            if (substr($attributes['SensorAddr_hex'], 0, 4) == substr($attributes['FullAddress_hex'], 0, 4)) {
                                // We only want to use the last 2 characters from SensorAddr_hex
                                // EF0010XX -> 000000XX
                                $returnID = '000000' . substr($returnID, strlen($returnID) - 2, 4);
                            }
                            $create['configuration']['ReturnID'] = $returnID;
                        }
                        $device['create'] = $create;
                    }
                    // Override and make a nicer name - even for unsupported ones
                    $device['address'] = sprintf("%s (%d)", $attributes['Address_hex'], intval($attributes['Address']));
                    break;

                default:
                    break;
            }
            $configurator[] = $device;
        }

        private function getID($path, $values)
        {
            $getID = function ($parent, $name) use ($values) {
                foreach ($values as $element) {
                    if ($element['parent'] == $parent && $element['name'] == $name) {
                        return $element['id'];
                    }
                }
                return 0;
            };
            $id = 0;
            foreach ($path as $name) {
                $id = $getID($id, $name);
            }
            return $id;
        }

        private function searchDevice($deviceID, $guid): int
        {
            $gatewayID = $this->getGatewayID();
            $ids = IPS_GetInstanceListByModuleID($guid);
            foreach ($ids as $id) {
                if ((IPS_GetProperty($id, 'DeviceID') == $deviceID) && (IPS_GetInstance($id)['ConnectionID'] == $gatewayID)) {
                    return $id;
                }
            }
            return 0;
        }
    }
