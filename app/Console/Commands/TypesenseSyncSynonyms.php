<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class TypesenseSyncSynonyms extends Command
{
    protected $signature = 'typesense:sync-synonyms {--dry : Show payload only}';

    protected $description = 'Push the English, French and Arabic synonym groups to Typesense';

    /** @var array<string, list<string>> word groups that mean the same thing, in English, French and Arabic */
    private const GROUPS = [
        'earphones' => ['earphones', 'earphone', 'earbuds', 'earbud', 'headphones', 'headphone', 'headset', 'écouteurs', 'écouteur', 'casque audio', 'سماعات', 'سماعة'],
        'phone-cover' => ['phone case', 'phone cover', 'coque', 'coque téléphone', 'étui téléphone', 'جراب', 'كفر جوال'],
        'charger' => ['charger', 'chargeur', 'شاحن'],
        'power-bank' => ['power bank', 'powerbank', 'batterie externe', 'باور بانك'],
        'cable' => ['cable', 'câble', 'كابل'],
        'speaker' => ['speaker', 'bluetooth speaker', 'enceinte', 'haut-parleur', 'مكبر صوت'],
        'laptop' => ['laptop', 'notebook computer', 'ordinateur portable', 'لابتوب'],
        'mouse' => ['computer mouse', 'souris', 'ماوس'],
        'camera' => ['camera', 'caméra', 'appareil photo', 'كاميرا'],
        'watch' => ['watch', 'wristwatch', 'montre', 'ساعة', 'ساعة يد'],
        'smartwatch' => ['smartwatch', 'smart watch', 'montre connectée', 'ساعة ذكية'],
        'shoes' => ['shoes', 'shoe', 'footwear', 'chaussures', 'chaussure', 'حذاء', 'أحذية', 'جزمة'],
        'sneakers' => ['sneakers', 'sneaker', 'trainers', 'running shoes', 'sport shoes', 'baskets', 'حذاء رياضي'],
        'sandals' => ['sandals', 'sandal', 'sandales', 'sandale', 'صندل'],
        'slippers' => ['slippers', 'chaussons', 'pantoufles', 'شبشب', 'نعال'],
        'bag' => ['bag', 'bags', 'sac', 'sacs', 'حقيبة', 'شنطة'],
        'handbag' => ['handbag', 'purse', 'sac à main', 'حقيبة يد'],
        'backpack' => ['backpack', 'rucksack', 'school bag', 'cartable', 'sac à dos', 'sac scolaire', 'حقيبة ظهر', 'شنطة مدرسية'],
        'pencil-case' => ['pencil case', 'trousse', 'مقلمة'],
        'notebook' => ['notebook', 'exercise book', 'cahier', 'دفتر'],
        'pen' => ['pen', 'pens', 'stylo', 'stylos', 'قلم'],
        'school-supplies' => ['school supplies', 'stationery', 'fournitures scolaires', 'papeterie', 'أدوات مدرسية', 'قرطاسية'],
        'wallet' => ['wallet', 'portefeuille', 'محفظة', 'بوك'],
        'belt' => ['belt', 'ceinture', 'حزام'],
        'hat' => ['hat', 'chapeau', 'قبعة'],
        'cap' => ['cap', 'baseball cap', 'casquette', 'كاب'],
        'socks' => ['socks', 'chaussettes', 'جوارب'],
        'dress' => ['dress', 'dresses', 'robe', 'robes', 'فستان', 'فساتين'],
        'shirt' => ['shirt', 'chemise', 'قميص'],
        'tshirt' => ['tshirt', 't-shirt', 't shirt', 'tee', 'tees', 'tee-shirt', 'تيشيرت'],
        'pants' => ['pants', 'trousers', 'pantalon', 'بنطلون'],
        'jeans' => ['jeans', 'denim', 'jean', 'جينز'],
        'jacket' => ['jacket', 'coat', 'veste', 'manteau', 'جاكيت', 'معطف'],
        'hoodie' => ['hoodie', 'sweatshirt', 'sweat à capuche', 'هودي'],
        'bra' => ['bra', 'soutien-gorge', 'حمالة صدر'],
        'swimsuit' => ['swimsuit', 'swimwear', 'bikini', 'maillot de bain', 'مايوه'],
        'sunglasses' => ['sunglasses', 'lunettes de soleil', 'نظارة شمسية'],
        'glasses' => ['glasses', 'eyeglasses', 'lunettes', 'نظارة'],
        'jewelry' => ['jewelry', 'jewellery', 'bijoux', 'مجوهرات', 'اكسسوارات'],
        'necklace' => ['necklace', 'collier', 'قلادة', 'عقد', 'سلسال'],
        'ring' => ['ring', 'bague', 'خاتم'],
        'earrings' => ['earrings', 'boucles d\'oreilles', 'حلق', 'أقراط'],
        'bracelet' => ['bracelet', 'سوار', 'أسورة', 'أساور'],
        'wig' => ['wig', 'perruque', 'باروكة'],
        'perfume' => ['perfume', 'fragrance', 'parfum', 'عطر'],
        'makeup' => ['makeup', 'make-up', 'maquillage', 'مكياج'],
        'lipstick' => ['lipstick', 'rouge à lèvres', 'أحمر شفاه'],
        'cream' => ['cream', 'crème', 'كريم'],
        'hair-dryer' => ['hair dryer', 'sèche-cheveux', 'سشوار', 'مجفف شعر'],
        'toys' => ['toy', 'toys', 'jouet', 'jouets', 'لعبة', 'ألعاب'],
        'baby' => ['baby', 'bébé', 'رضيع'],
        'men' => ['men', 'mens', 'men\'s', 'man', 'homme', 'hommes', 'رجالي', 'رجال'],
        'women' => ['women', 'womens', 'women\'s', 'woman', 'femme', 'femmes', 'نسائي', 'نساء'],
        'girls' => ['girls', 'girl', 'fille', 'filles', 'بنات'],
        'boys' => ['boys', 'boy', 'garçon', 'garçons', 'أولاد'],
        'kitchen' => ['kitchen', 'cuisine', 'مطبخ'],
        'frying-pan' => ['frying pan', 'pan', 'poêle', 'مقلاة'],
        'knife' => ['knife', 'knives', 'couteau', 'سكين'],
        'water-bottle' => ['water bottle', 'bottle', 'gourde', 'bouteille', 'زجاجة ماء', 'مطارة'],
        'mug' => ['mug', 'cup', 'tasse', 'كوب'],
        'lamp' => ['lamp', 'lampe', 'مصباح'],
        'pillow' => ['pillow', 'oreiller', 'وسادة', 'مخدة'],
        'blanket' => ['blanket', 'couverture', 'بطانية'],
        'bed-sheet' => ['bed sheet', 'sheets', 'drap', 'شرشف'],
        'curtain' => ['curtain', 'curtains', 'rideau', 'rideaux', 'ستارة'],
        'storage-box' => ['storage box', 'organizer', 'boîte de rangement', 'صندوق تخزين'],
        'car' => ['car', 'voiture', 'سيارة'],
        'dog' => ['dog', 'chien', 'كلب'],
        'cat' => ['cat', 'chat', 'قطة'],
        'pet' => ['pet', 'pets', 'animal de compagnie', 'حيوان أليف'],
        'fitness' => ['fitness', 'gym', 'musculation', 'لياقة'],
        'massager' => ['massager', 'masseur', 'appareil de massage', 'مدلك'],
        'hijab' => ['hijab', 'headscarf', 'حجاب', 'شيلة', 'طرحة'],
        'scarf' => ['scarf', 'foulard', 'écharpe', 'وشاح', 'شال'],
        'skirt' => ['skirt', 'jupe', 'تنورة'],
        'blouse' => ['blouse', 'chemisier', 'بلوزة'],
        'pyjamas' => ['pajamas', 'pyjamas', 'pyjama', 'بيجاما', 'بجامة'],
        'kaftan' => ['kaftan', 'caftan', 'jalabiya', 'جلابية', 'قفطان'],
        'abaya' => ['abaya', 'عباية'],
        'cufflinks' => ['cufflinks', 'boutons de manchette', 'كبكات', 'أزرار أكمام'],
        'tie' => ['necktie', 'cravate', 'ربطة عنق', 'كرفتة'],
        'umbrella' => ['umbrella', 'parapluie', 'مظلة'],
    ];

    public function handle(): int
    {
        if (! config('typesense.enabled')) {
            $this->warn('Typesense is disabled (SEARCH_DRIVER != typesense).');
            return self::SUCCESS;
        }

        $synonyms = [];

        // Shoppers search in English, French and Arabic, often with a different word than the supplier title uses.
        foreach (self::GROUPS as $id => $words) {
            $synonyms[] = ['id' => $id, 'synonyms' => $words];
        }
        // One-way: "kids" also finds girls' and boys' items, but "girls" must not return boys' items.
        $synonyms[] = ['id' => 'kids', 'root' => 'kids', 'synonyms' => ['children', 'child', 'kid', 'enfants', 'enfant', 'أطفال', 'girls', 'boys']];

        // No category-derived sets: slugs hold the whole category path, so they made searches broader, not better.

        if ($this->option('dry')) {
            $this->line(json_encode($synonyms, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            return self::SUCCESS;
        }

        $config = config('typesense');
        $node = $config['nearest_node'] ?? $config['nodes'][0];
        $base = sprintf('%s://%s:%s', $node['protocol'], $node['host'], $node['port']);
        $collection = $config['collection'];

        $client = Http::withHeaders([
                'X-TYPESENSE-API-KEY' => $config['api_key'],
                'Content-Type' => 'application/json',
            ])
            ->baseUrl($base)
            ->timeout($config['connection_timeout_seconds'] ?? 2)
            ->acceptJson();

        foreach ($synonyms as $set) {
            $payload = ['synonyms' => $set['synonyms']];
            if (isset($set['root'])) {
                $payload['root'] = $set['root'];
            }

            $resp = $client->put("/collections/{$collection}/synonyms/{$set['id']}", $payload);
            if (! $resp->successful()) {
                $this->error('Failed to push synonym ' . $set['id'] . ': ' . $resp->body());
                return self::FAILURE;
            }
        }

        $this->info('Pushed ' . count($synonyms) . ' synonym sets to Typesense.');
        return self::SUCCESS;
    }
}
