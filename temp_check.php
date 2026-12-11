$results = DB::select('SELECT id, first_name, last_name, email FROM users WHERE first_name LIKE ? OR last_name LIKE ?', ['%Tahir%', '%Ashraf%']);
foreach($results as $r) { echo $r->id . ' | ' . $r->first_name . ' ' . $r->last_name . ' | ' . $r->email . "\n"; }
