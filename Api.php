<?php
/**
 * Api class file
 */


namespace bariew\tranzila;


/**
 * Class Api
 * @package bariew\tranzila
 *
 * @url http://doctr6.interspace.net/
 *
 */
class Api
{
    const URL = 'https://api.tranzila.com/v1';
    private $key, $secret, $terminal;

    /**
     * Main Api instance method
     * @param $key
     * @param $secret
     * @param $terminalName
     * @return static
     */
    public static function instance($key, $secret, $terminalName)
    {
        $model = new static();
        $model->key = $key;
        $model->secret = $secret;
        $model->terminal = $terminalName;
        return $model;
    }

    /**
     * Use this if you have Yii framework running in your app
     * @return static
     */
    public static function yii()
    {
        return static::instance(
            \Yii::$app->params['tranzila']['api_key'],
            \Yii::$app->params['tranzila']['api_secret'],
            \Yii::$app->params['tranzila']['api_terminal']
        );
    }

    /**
     * Get existing client payments by his email or sto_id
     * @param array $params
     * @return false|array
     * @example  ['sto_id' => 4111, 'sto_status' => 'active', 'client_internal_id' => 9111, 'client_name' => 'Pavel', 'client_id' => '01234111', 'client_email' => 'mailaddress@domain.tld', 'token' => 'f12cF45cI7898t71111', 'last_4_digits' => '0126', 'card_holder_id' => '01234563', 'bank_account_number' => '073111', 'response_language' => 'english',]
     */
    public function get($params = [])
    {
        if (isset($params['client_email'])) {
            $params['client_email'] = str_replace('+', ' ', $params['client_email']);
        }
        return $this->request('/stos/get', $params)['stos'] ?? [];
    }

    /**
     * Create a new recurring payment
     * @param array $params
     * @return false|string
     * @example ['sto_payments_number' => 12, 'charge_frequency' => 'monthly', 'first_charge_date' => '2020-05-04', 'charge_dom' => 25, 'client' => array ( 'internal_id' => 584111, 'name' => 'Pavel', 'id' => '01234563', 'email' => 'mailaddress@domain.tld', 'address' => 'some address line', 'phone_country_code' => '44', 'phone_area_code' => '001', 'phone_number' => '555-1111', ), 'item' => array ( 'internal_id' => 41111, 'code' => 'AA-1246-111-B', 'name' => 'Pavel', 'unit_price' => 230, 'units_number' => 2, 'price_currency' => 'ILS', 'price_type' => 'G', 'vat_percent' => 17, ), 'card' => array ( 'token' => 'f12cF45cI7898t11111', 'expire_month' => 4, 'expire_year' => 2024, 'card_holder_id' => '01234563', 'card_holder_name' => 'Pavel', ), 'msv' => array ( 'bank_code' => 12, 'branch_code' => '659', 'account_number' => '127111', ), 'response_language' => 'english', 'created_by_user' => 'Pavel',]
     */
    public function create($params = [])
    {
        return $this->request('/sto/create', $params);
    }

    /**
     * Upgrade an old recurring payment to new price (deactivates the old payment and creates a new one)
     * @param integer $sto_id
     * @param float $price
     * @param string $date
     * @param string $period
     * @return bool|integer sto_id
     * @throws \Exception
     */
    public function upgrade($sto_id, $price, $date = null, $period = 'monthly')
    {
        if (!$sto = $this->getSto($sto_id)) {
            return false;
        }
        $date = $date ? : date('Y-m-d');
        $day = date('d', strtotime($date));

        $response = $this->create([
            'sto_payments_number' => 9999,
            'charge_frequency' => $period,
            'first_charge_date' => $date,
            'charge_dom' => (int) ($day > 28 ? 28 : $day), // charge day
            'client' => $sto['client'],
            'item' => array_merge($sto['item'], [
                'unit_price' => $price,
//              'code' => 'AA-1246-111-B',
//              'name' => 'HDMI',
            ], [
                'units_number' => (int) $sto['item']['units_number'],
                'vat_percent' => (int) $sto['item']['vat_percent'],
            ]),
            'card' => array_merge($sto['card'], [
                'expire_month' => (int) $sto['card']['expire_month'],
                'expire_year' => 2000 + (int) $sto['card']['expire_year'],
            ]),
            'response_language' => 'english',
            //   'msv' => ['bank_code' => 12, 'branch_code' => '659', 'account_number' => '127111',],
            // 'created_by_user' => 'Pavel',
        ]);
        if($response['error_code']) {
            throw new \Exception("Tranzila upgrade error: " . json_encode($sto). json_encode($response));
        }
        $this->activate($sto_id, false);
        return $response['sto_id'];
    }

    /**
     * Makes an instant payment
     * @param integer $sto_id
     * @param float $price
     * @return bool
     * @throws \Exception
     */
    public function pay($sto_id, $price)
    {
        if (!$sto = $this->getSto($sto_id)) {
            return false;
        }
        if (!$this->checkCard($sto)) {
            return false;
        }
        $response = $this->request('/transaction/credit_card/create', [
            'terminal_name' => $this->terminal,
            'expire_month' => (int) $sto['card']['expire_month'],
            'expire_year' => 2000 + (int) $sto['card']['expire_year'],
            'card_number' => $sto['card']['token'],
            'items' => [array_merge($sto['item'], ['unit_price' => $price], [
                'units_number' => (int) $sto['item']['units_number'],
                'vat_percent' => (int) $sto['item']['vat_percent'],
            ])],
        ]);
        if ($response['error_code']) {
            throw new \Exception("Tranzila pay error: " . json_encode($sto). json_encode($response));
        }
        return true;
    }

    /**
     * Checks if the card is not expired
     * @param array $sto
     * @return bool
     */
    public function checkCard($sto)
    {
        return ($sto['card']['expire_year'] > date('y'))
            || ($sto['card']['expire_year'] == date('y')
                && $sto['card']['expire_month'] >= date('m')
            );
    }

    /**
     * Updates recurring payment
     * @param $id
     * @param array $params
     * @return false|string
     * @throws \Exception
     * @example Api::update(['sto_status' => 'inactive', 'response_language' => 'english', 'updated_by_user' => 'Pavel',])
     */
    public function update($id, $params = [])
    {
        return $this->request('/sto/update', array_merge(['sto_id' => (int) $id], $params));
    }

    /**
     * Actives/deactivates an old recurring payment
     * @param $sto_id
     * @param bool $activate
     * @return false|string
     * @throws \Exception
     */
    public function activate($sto_id, $activate = true)
    {
        return $sto_id ? $this->update($sto_id, ['sto_status' => ($activate ? 'active' : 'inactive'), 'response_language' => 'english', 'updated_by_user' => 'projecteam',]) : false;
    }


    // PRIVATE

    /**
     * Gets all payment's info by sto_id
     * @param int $id
     * @return mixed
     */
    private function getSto($id)
    {
        if (!$stos = $this->get(['sto_id' => $id])) {
            throw new \Exception("Tranzila error - cant get sto {$id}: ");
        }
        $sto = end($stos);
        $sto['client']['email'] = str_replace(' ', '+', $sto['client']['email']);
        $sto['client']['internal_id'] = (int) $sto['client']['internal_id'];
        $sto['client']['phone_number'] = $sto['client']['phone_number'] ? : "123-1231";
        return $sto;
    }

    /**
     * Sends the request to Tranzila server
     * @param string $url
     * @param array $data
     * @return false|string
     * @throws \Exception
     */
    private function request($url, $data = [])
    {
        $json = trim(json_encode(array_merge(['terminal_name' => $this->terminal,], $data)));
        $time = time();
        $nonce = bin2hex(random_bytes(40)); //actually 80 characters string
        $accessToken = hash_hmac('sha256',$this->key, $this->secret . $time . $nonce);

        $ch = curl_init(static::URL . $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLINFO_HEADER_OUT, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
                'Content-Type: application/json',
                'Content-Length: ' . strlen($json),
                'X-tranzila-api-app-key: ' . $this->key,
                'X-tranzila-api-request-time:' . $time,
                'X-tranzila-api-nonce:' . $nonce,
                'X-tranzila-api-access-token:' . $accessToken
            )
        );

        $data = curl_exec($ch);
        curl_close($ch);
        return json_decode($data, true);
    }
}