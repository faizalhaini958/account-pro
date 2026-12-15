export const MALAYSIA_STATES = [
    'Johor', 'Kedah', 'Kelantan', 'Melaka', 'Negeri Sembilan',
    'Pahang', 'Perak', 'Perlis', 'Pulau Pinang', 'Sabah',
    'Sarawak', 'Selangor', 'Terengganu', 'Wilayah Persekutuan Kuala Lumpur',
    'Wilayah Persekutuan Labuan', 'Wilayah Persekutuan Putrajaya',
];

export const COUNTRIES = [
    'Malaysia', 'Singapore', 'Indonesia', 'Thailand', 'Brunei', 'Vietnam', 'Philippines', 'Other',
];

// Suggestions only: users can still enter a town that is not in this list.
export const MALAYSIA_CITIES_BY_STATE: Record<string, string[]> = {
    Johor: ['Batu Pahat', 'Johor Bahru', 'Kluang', 'Kota Tinggi', 'Muar', 'Pasir Gudang', 'Segamat', 'Skudai'],
    Kedah: ['Alor Setar', 'Jitra', 'Kulim', 'Langkawi', 'Sungai Petani'],
    Kelantan: ['Bachok', 'Gua Musang', 'Kota Bharu', 'Kuala Krai', 'Machang', 'Pasir Mas', 'Tanah Merah', 'Tumpat'],
    Melaka: ['Alor Gajah', 'Ayer Keroh', 'Jasin', 'Melaka'],
    'Negeri Sembilan': ['Kuala Pilah', 'Nilai', 'Port Dickson', 'Seremban'],
    Pahang: ['Bentong', 'Cameron Highlands', 'Jerantut', 'Kuantan', 'Raub', 'Temerloh'],
    Perak: ['Batu Gajah', 'Ipoh', 'Kuala Kangsar', 'Lumut', 'Sitiawan', 'Taiping', 'Teluk Intan'],
    Perlis: ['Arau', 'Kangar', 'Kuala Perlis'],
    'Pulau Pinang': ['Bayan Lepas', 'Batu Ferringhi', 'Bukit Mertajam', 'Butterworth', 'George Town', 'Seberang Jaya'],
    Sabah: ['Keningau', 'Kota Kinabalu', 'Lahad Datu', 'Sandakan', 'Semporna', 'Tawau'],
    Sarawak: ['Bintulu', 'Kuching', 'Limbang', 'Miri', 'Sibu', 'Sri Aman'],
    Selangor: ['Ampang', 'Bangi', 'Cyberjaya', 'Kajang', 'Klang', 'Petaling Jaya', 'Puchong', 'Rawang', 'Shah Alam', 'Subang Jaya'],
    Terengganu: ['Chukai', 'Dungun', 'Kuala Besut', 'Kuala Terengganu', 'Marang'],
    'Wilayah Persekutuan Kuala Lumpur': ['Kuala Lumpur'],
    'Wilayah Persekutuan Labuan': ['Labuan'],
    'Wilayah Persekutuan Putrajaya': ['Putrajaya'],
};
