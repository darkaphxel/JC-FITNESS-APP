<?php
// ============================================================
// JC Fitness demo seeder — people, places and the 10 trainers
// ============================================================

const DD_MALE = ['Juan', 'Jose', 'Mark', 'John', 'Michael', 'Christian', 'Joshua', 'Angelo', 'Carlo', 'Paolo', 'Miguel', 'Gabriel',
    'Rafael', 'Joel', 'Jerome', 'Kevin', 'Ryan', 'Bryan', 'Jayson', 'Jomar', 'Renz', 'Kenneth', 'Aldrin', 'Arvin', 'Ramon', 'Rodel',
    'Rogelio', 'Ernesto', 'Eduardo', 'Fernando', 'Dennis', 'Allan', 'Ronald', 'Raymond', 'Marvin', 'Noel', 'Nestor', 'Romeo',
    'Dominic', 'Francis', 'Patrick', 'Vincent', 'Lester', 'Jericho', 'Ivan', 'Earl', 'Neil', 'Jeffrey', 'Gilbert', 'Darwin', 'Lance',
    'Nathaniel', 'Adrian', 'Benedict', 'Cedric', 'Elmer', 'Lorenzo', 'Marco', 'Enzo', 'Ethan', 'Andrei', 'Alvin', 'Arnel', 'Reynaldo',
    'Danilo', 'Rolando', 'Virgilio', 'Paul', 'Jasper', 'Jeric', 'Ralph', 'Karl', 'Kurt', 'Bernard', 'Melvin', 'Emmanuel', 'Rey',
    'Mario', 'Jessie', 'Tristan', 'Gerald', 'Harold', 'Clarence', 'Wilfredo', 'Jonathan', 'Ariel', 'Rommel', 'Edgar', 'Rhenz', 'Jhon',
    'John Paul', 'Mark Anthony', 'John Carlo', 'Jan Michael', 'Juan Miguel', 'Carl Joseph', 'John Lloyd', 'Kian', 'Rafael Jose'];

const DD_FEMALE = ['Maria', 'Ana', 'Kristine', 'Jasmine', 'Angelica', 'Nicole', 'Camille', 'Patricia', 'Andrea', 'Bea', 'Catherine',
    'Charmaine', 'Christine', 'Danica', 'Diane', 'Elaine', 'Erica', 'Faith', 'Grace', 'Hazel', 'Ivy', 'Jane', 'Janine', 'Jennifer',
    'Jessa', 'Joanna', 'Joy', 'Joyce', 'Katrina', 'Kimberly', 'Lea', 'Liza', 'Lovely', 'Mae', 'Maricel', 'Marites', 'Marjorie',
    'Michelle', 'Mikaela', 'Nina', 'Pamela', 'Princess', 'Rachelle', 'Rhea', 'Rose', 'Sheila', 'Stephanie', 'Trisha', 'Vanessa',
    'Veronica', 'Yvonne', 'Aira', 'Alyssa', 'Bianca', 'Carla', 'Clarisse', 'Czarina', 'Denise', 'Ella', 'Frances', 'Gwen', 'Hannah',
    'Irish', 'Kaye', 'Lyka', 'Mariel', 'Monica', 'Nikka', 'Rica', 'Roselle', 'Sofia', 'Tricia', 'Ysabel', 'Precious', 'Cherry',
    'Analyn', 'Rowena', 'Gemma', 'Lorna', 'Marilou', 'Teresita', 'Rosario', 'Abigail', 'Kathleen', 'Jillian', 'Regine', 'Shaira',
    'Mary Joy', 'Anne Marie', 'Mary Grace', 'Kristine Joy', 'Ma. Cristina', 'Rose Ann', 'Mary Ann', 'Jhoanna'];

const DD_LAST = ['Santos', 'Reyes', 'Cruz', 'Bautista', 'Ocampo', 'Garcia', 'Mendoza', 'Torres', 'Tomas', 'Andrada', 'Castillo',
    'Flores', 'Villanueva', 'Ramos', 'Castro', 'Rivera', 'Aquino', 'Navarro', 'Salazar', 'Mercado', 'Gonzales', 'Lopez', 'Hernandez',
    'Perez', 'De Leon', 'Dela Cruz', 'Del Rosario', 'De Guzman', 'Pascual', 'Domingo', 'Fernandez', 'Aguilar', 'Manalo', 'Valdez',
    'Soriano', 'Gutierrez', 'Dizon', 'Lim', 'Tan', 'Sy', 'Go', 'Chua', 'Robles', 'Morales', 'Jimenez', 'Panganiban', 'Mallari',
    'Pineda', 'Sison', 'Galang', 'Lacson', 'Magbanua', 'Macaraeg', 'Dimaculangan', 'Bernardo', 'Cabrera', 'Corpuz', 'Evangelista',
    'Ferrer', 'Ignacio', 'Javier', 'Lagman', 'Mangubat', 'Natividad', 'Ordoñez', 'Padilla', 'Quiambao', 'Roxas', 'Salvador',
    'Samonte', 'Tolentino', 'Umali', 'Velasco', 'Yap', 'Zamora', 'Abad', 'Agustin', 'Alcantara', 'Alvarez', 'Antonio', 'Aragon',
    'Arellano', 'Austria', 'Bañez', 'Baltazar', 'Bello', 'Buenaventura', 'Calderon', 'Caballero', 'Carreon', 'Cortez', 'Cuevas',
    'Dantes', 'David', 'Delos Santos', 'Diaz', 'Enriquez', 'Espiritu', 'Estrada', 'Gomez', 'Guevarra', 'Ilagan', 'Lacsamana',
    'Mendiola', 'Medina', 'Nolasco', 'Ortega', 'Pacheco', 'Peñaflor', 'Rosales', 'Sarmiento', 'Tiongson', 'Vergara', 'Villareal',
    'Aguinaldo', 'Mojica', 'Saquilayan', 'Bayot', 'Remulla', 'Erni', 'Lontoc', 'Mangahas', 'Dimaano', 'Batallones'];

// Cavite cities around the two Dasmariñas branches: [weight, zip, [barangays]]
const DD_CITIES = [
    'Dasmariñas'        => [52, '4114', ['Salitran I', 'Salitran II', 'Salitran III', 'Sampaloc I', 'Sampaloc II', 'Sampaloc IV',
                                         'Paliparan I', 'Paliparan II', 'Paliparan III', 'Burol I', 'Burol II', 'Langkaan I', 'Langkaan II',
                                         'Salawag', 'San Agustin I', 'San Agustin II', 'Zone I', 'Zone II', 'Zone IV', 'Sabang', 'Fatima I',
                                         'San Jose', 'Victoria Reyes', 'Emmanuel Bergado I', 'Datu Esmael', 'San Simon', 'Santa Cruz I', 'San Miguel']],
    'General Trias'     => [12, '4107', ['Buenavista I', 'Buenavista II', 'Buenavista III', 'Pasong Camachile I', 'San Francisco',
                                         'Manggahan', 'Santiago', 'Tejero', 'Pinagtipunan', 'Bacao II', 'Navarro', 'Javalera', 'Biclatan']],
    'Imus'              => [10, '4103', ['Anabu I-A', 'Anabu II-D', 'Bucandala III', 'Malagasang I-A', 'Tanzang Luma IV', 'Medicion II-A',
                                         'Bayan Luma VII', 'Pag-asa II', 'Alapan I-B', 'Buhay na Tubig', 'Toclong I-A']],
    'Silang'            => [6,  '4118', ['Biga I', 'Lumil', 'Tubuan I', 'Puting Kahoy', 'Sabutan', 'Munting Ilog', 'Poblacion IV', 'Kaong']],
    'Bacoor'            => [4,  '4102', ['Molino II', 'Molino III', 'Molino IV', 'Niog I', 'Queens Row East', 'Mambog III', 'Habay I']],
    'Carmona'           => [4,  '4116', ['Maduya', 'Milagrosa', 'Mabuhay', 'Lantic', 'Bancal', 'Cabilang Baybay']],
    'General Mariano Alvarez' => [5, '4117', ['Poblacion 1', 'Poblacion 3', 'San Gabriel', 'Gavino Maderan', 'Kapitan Kua', 'Jacinto Lumbreras']],
    'Trece Martires'    => [3,  '4109', ['Cabezas', 'De Ocampo', 'Hugo Perez', 'Lallana', 'Luciano', 'Osorio']],
    'Tanza'             => [2,  '4108', ['Amaya I', 'Bagtas', 'Biga', 'Daang Amaya II', 'Sahud Ulan', 'Paradahan I']],
    'Kawit'             => [2,  '4104', ['Binakayan', 'Magdalo', 'Marulas', 'Panamitan', 'Tabon I']],
];
const DD_SUBDIVISIONS = ['Camella Dasmariñas', 'Mabuhay City', 'Avida Village', 'Grand Parkplace Village', 'Metrogate Estates',
    'Brookside Hills', 'Pacific Village', 'Elizabeth Homes', 'Sunnybrooke', 'Woodland Park', 'Lancaster New City', 'Bellefort Estates',
    'Villa de Primarosa', 'Southern Plains', 'Golden City', 'Belvedere Townhomes', 'Bria Homes', 'Lumina Homes', 'Cityland Pines',
    'Orchard Residential Estates', 'Ponticelli Gardens', 'Mary Cris Complex', 'Victoria Homes', 'NHA Bulihan'];
const DD_STREETS = ['Aguinaldo Highway', "Governor's Drive", 'Congressional Avenue', 'Mangubat Avenue', 'Salawag-Paliparan Road',
    'Molino-Paliparan Road', 'Sampaloc Road', 'Camerino Avenue', 'Don Placido Campos Avenue', 'Emilio Aguinaldo Street', 'Mabini Street',
    'Rizal Street', 'Bonifacio Street', 'Luna Street', 'Burgos Street', 'Arnaldo Highway', 'Crisanto delos Reyes Avenue'];

const DD_MOBILE_PREFIX = ['0905', '0906', '0915', '0916', '0917', '0926', '0927', '0935', '0936', '0945', '0955', '0956', '0965', '0966',
    '0975', '0977', '0995', '0997', '0907', '0908', '0909', '0910', '0912', '0918', '0919', '0920', '0921', '0928', '0929', '0939',
    '0947', '0949', '0951', '0961', '0998', '0999', '0991', '0992', '0993'];
const DD_IP_PREFIX = ['112.198', '49.145', '110.54', '175.176', '112.200', '120.28', '124.6', '136.158', '180.190', '122.52'];

// PARQ "Yes" answers (q1–q7) and the health note a member might add for them
const DD_PARQ_YES_WEIGHT = [5 => 45, 6 => 20, 4 => 12, 1 => 7, 2 => 6, 3 => 4, 7 => 6];
const DD_HEALTH_NOTES = [
    1 => ['Mild heart murmur — cleared by cardiologist for moderate exercise', 'History of arrhythmia, doctor-cleared for light to moderate activity'],
    2 => ['Occasional chest tightness during heavy cardio; consulted a doctor'],
    3 => ['Had chest pain last month, ECG normal per doctor'],
    4 => ['Occasional vertigo', 'Low blood pressure, gets dizzy when standing up fast'],
    5 => ['Old knee injury (ACL), cleared by doctor', 'Lower back pain', 'Sprained ankle last year, fully healed', 'Shoulder impingement — avoid heavy overhead press', 'Mild scoliosis'],
    6 => ['Hypertension — on maintenance medication', 'Takes losartan for high blood pressure'],
    7 => ['Asthma — brings inhaler', 'Recovering from dengue last month'],
];

const DD_OTHER_SOURCES = ['Flyer at SM Dasmariñas', 'Saw the tarpaulin along Aguinaldo Highway', 'Company wellness partner',
    'Saw the gym from the jeepney', 'Recommended by my doctor', 'Barangay fun run booth', 'YouTube ad'];

/**
 * The 10 demo trainers. First names of six match the published homepage testimonials
 * (Mark, Mike, Paul, Alex, Rachel, David) so those quotes stay true after the old
 * trainers are removed. specs: [name => Primary|Secondary|Certified]; weight = how
 * often members end up with them (uneven load); hours = [weekday => [start, end]].
 */
function ddTrainers(): array {
    $wk = fn(string $s, string $e, string $sat = null, string $sun = null) => array_filter([
        'Monday' => [$s, $e], 'Tuesday' => [$s, $e], 'Wednesday' => [$s, $e], 'Thursday' => [$s, $e], 'Friday' => [$s, $e],
        'Saturday' => $sat ? explode('-', $sat) : null, 'Sunday' => $sun ? explode('-', $sun) : null]);
    return [
        ['first' => 'Mark', 'last' => 'Bautista', 'gender' => 'M', 'branch' => 1, 'hire' => '2021-06-14', 'years' => 9, 'rate' => 650, 'max' => 8, 'weight' => 1.6,
         'specs' => ['Strength' => 'Primary', 'Powerlifting' => 'Primary', 'Weight Training' => 'Secondary', 'Compound Lifts' => 'Certified'],
         'certs' => 'PhilSPEN Certified Strength Coach; NASM-CPT', 'bio' => 'Former varsity powerlifter. Loves teaching the big three lifts with clean, safe technique.',
         'hours' => $wk('06:00:00', '15:00:00', '07:00-13:00'), 'phone' => '09171234501',
         'quality' => [0.70, 0.16, 0.14], 'cat' => ['rating_knowledge' => 0.6, 'rating_safety' => 0.4, 'rating_punctuality' => -0.2]],
        ['first' => 'Mike', 'last' => 'Tolentino', 'gender' => 'M', 'branch' => 1, 'hire' => '2022-02-01', 'years' => 6, 'rate' => 550, 'max' => 8, 'weight' => 1.3,
         'specs' => ['Bodybuilding' => 'Primary', 'Hypertrophy' => 'Primary', 'Weight Training' => 'Primary', 'Strength' => 'Secondary'],
         'certs' => 'ACE Certified Personal Trainer', 'bio' => 'Physique coach focused on hypertrophy programming and progressive overload.',
         'hours' => $wk('13:00:00', '22:00:00', '10:00-18:00'), 'phone' => '09181234502',
         'quality' => [0.64, 0.19, 0.17], 'cat' => ['rating_motivation' => 0.5, 'rating_effectiveness' => 0.3, 'rating_communication' => -0.2]],
        ['first' => 'Alex', 'last' => 'Mercado', 'gender' => 'M', 'branch' => 1, 'hire' => '2022-08-15', 'years' => 5, 'rate' => 500, 'max' => 7, 'weight' => 0.8,
         'specs' => ['Sports Training' => 'Primary', 'Athletic Performance' => 'Primary', 'Agility' => 'Secondary', 'Endurance' => 'Secondary'],
         'certs' => 'BS Sports Science (UST); NSCA-CSCS', 'bio' => 'Works with weekend basketball and volleyball players on speed, agility and injury prevention.',
         'hours' => $wk('15:00:00', '22:00:00', null, '08:00-14:00'), 'phone' => '09271234503',
         'quality' => [0.59, 0.20, 0.21], 'cat' => ['rating_motivation' => 0.4, 'rating_knowledge' => 0.2, 'rating_punctuality' => -0.3]],
        ['first' => 'David', 'last' => 'Ramos', 'gender' => 'M', 'branch' => 1, 'hire' => '2021-11-08', 'years' => 7, 'rate' => 550, 'max' => 8, 'weight' => 1.1,
         'specs' => ['Weight Loss' => 'Primary', 'HIIT' => 'Primary', 'Cardio' => 'Secondary', 'Fat Burning' => 'Secondary'],
         'certs' => 'NASM-CPT; Precision Nutrition Level 1', 'bio' => 'Fat-loss coach who pairs HIIT with simple, Filipino-food-friendly meal habits.',
         'hours' => $wk('05:00:00', '13:00:00', '06:00-12:00'), 'phone' => '09351234504',
         'quality' => [0.56, 0.22, 0.22], 'cat' => ['rating_motivation' => 0.5, 'rating_punctuality' => 0.3, 'rating_knowledge' => -0.2]],
        ['first' => 'Jasmine', 'last' => 'Aquino', 'gender' => 'F', 'branch' => 1, 'hire' => '2023-03-01', 'years' => 4, 'rate' => 500, 'max' => 7, 'weight' => 1.0,
         'specs' => ['Toning' => 'Primary', 'Pilates' => 'Primary', 'Yoga' => 'Secondary', 'Weight Loss' => 'Secondary'],
         'certs' => 'STOTT Pilates Mat Certified; RYT-200 Yoga', 'bio' => 'Pilates and toning coach. Patient with beginners and big on posture and core control.',
         'hours' => $wk('07:00:00', '16:00:00', '08:00-14:00'), 'phone' => '09451234505',
         'quality' => [0.66, 0.18, 0.16], 'cat' => ['rating_communication' => 0.5, 'rating_professionalism' => 0.4, 'rating_effectiveness' => -0.1]],
        ['first' => 'Carlo', 'last' => 'Manalo', 'gender' => 'M', 'branch' => 1, 'hire' => '2024-01-15', 'years' => 3, 'rate' => 450, 'max' => 7, 'weight' => 0.7,
         'specs' => ['Endurance' => 'Primary', 'Cardio' => 'Primary', 'HIIT' => 'Secondary', 'Weight Loss' => 'Secondary'],
         'certs' => 'PATAFA Level 1 Running Coach', 'bio' => 'Marathoner who builds conditioning plans for runners and busy professionals.',
         'hours' => $wk('14:00:00', '22:00:00', null, '06:00-12:00'), 'phone' => '09561234506',
         'quality' => [0.48, 0.22, 0.30], 'cat' => ['rating_punctuality' => -0.5, 'rating_motivation' => 0.2, 'rating_communication' => -0.3]],
        ['first' => 'Paul', 'last' => 'Fernandez', 'gender' => 'M', 'branch' => 2, 'hire' => '2021-09-20', 'years' => 8, 'rate' => 600, 'max' => 8, 'weight' => 1.4,
         'specs' => ['Weight Loss' => 'Primary', 'Fat Burning' => 'Primary', 'Strength' => 'Secondary', 'Weight Training' => 'Secondary'],
         'certs' => 'ACE-CPT; First Aid & CPR (Philippine Red Cross)', 'bio' => 'Keeps clients accountable with weekly check-ins and realistic weight-loss targets.',
         'hours' => $wk('06:00:00', '15:00:00', '07:00-13:00'), 'phone' => '09661234507',
         'quality' => [0.62, 0.20, 0.18], 'cat' => ['rating_motivation' => 0.5, 'rating_effectiveness' => 0.3]],
        ['first' => 'Rachel', 'last' => 'Gonzales', 'gender' => 'F', 'branch' => 2, 'hire' => '2022-05-09', 'years' => 6, 'rate' => 550, 'max' => 7, 'weight' => 1.2,
         'specs' => ['Yoga' => 'Primary', 'Pilates' => 'Primary', 'Toning' => 'Secondary', 'Endurance' => 'Secondary'],
         'certs' => 'RYT-500 Yoga Alliance; Mobility Specialist', 'bio' => 'Mobility and yoga coach — great for desk workers with stiff hips and backs.',
         'hours' => $wk('08:00:00', '17:00:00', '08:00-14:00'), 'phone' => '09771234508',
         'quality' => [0.68, 0.17, 0.15], 'cat' => ['rating_safety' => 0.6, 'rating_communication' => 0.4, 'rating_motivation' => -0.1]],
        ['first' => 'Kristine', 'last' => 'Reyes', 'gender' => 'F', 'branch' => 2, 'hire' => '2024-06-03', 'years' => 3, 'rate' => 450, 'max' => 7, 'weight' => 0.9,
         'specs' => ['Hypertrophy' => 'Primary', 'Weight Training' => 'Primary', 'Bodybuilding' => 'Secondary', 'Toning' => 'Secondary'],
         'certs' => 'ISSA Certified Personal Trainer', 'bio' => 'Bikini-category competitor coaching glute and upper-body hypertrophy.',
         'hours' => $wk('12:00:00', '21:00:00', '09:00-15:00'), 'phone' => '09951234509',
         'quality' => [0.53, 0.23, 0.24], 'cat' => ['rating_knowledge' => 0.3, 'rating_punctuality' => -0.2, 'rating_safety' => -0.2]],
        ['first' => 'Jerome', 'last' => 'Castillo', 'gender' => 'M', 'branch' => 2, 'hire' => '2025-01-13', 'years' => 2, 'rate' => 400, 'max' => 7, 'weight' => 0.6,
         'specs' => ['Strength' => 'Primary', 'Powerlifting' => 'Primary', 'Sports Training' => 'Secondary', 'Endurance' => 'Secondary'],
         'certs' => 'NCII Fitness Coaching (TESDA)', 'bio' => 'Newest coach on the team; strength fundamentals and beginner-friendly barbell work.',
         'hours' => $wk('15:00:00', '23:00:00', null, '09:00-15:00'), 'phone' => '09981234510',
         'quality' => [0.43, 0.24, 0.33], 'cat' => ['rating_professionalism' => -0.4, 'rating_punctuality' => -0.4, 'rating_motivation' => 0.2]],
    ];
}

function ddAscii(string $s): string {
    $t = strtr($s, ['ñ' => 'n', 'Ñ' => 'N', 'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
    return strtolower(preg_replace('/[^A-Za-z]/', '', $t));
}
