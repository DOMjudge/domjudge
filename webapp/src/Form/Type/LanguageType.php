<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Entity\Contest;
use App\Entity\Executable;
use App\Entity\Language;
use App\Entity\Problem;
use App\Service\EventLogService;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

class LanguageType extends AbstractExternalIdEntityType
{
    private const TOGGLE_ATTRS = ['data-toggle' => 'toggle', 'data-size' => 'mini', 'data-on' => 'Yes', 'data-off' => 'No'];

    public function __construct(EventLogService $eventLogService, private readonly Packages $assets)
    {
        parent::__construct($eventLogService);
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $this->addExternalIdField($builder, Language::class);
        $builder->add('name', TextType::class, [
            'empty_data' => ''
        ]);
        $builder->add('requireEntryPoint', CheckboxType::class, [
            'required' => false,
            'attr' => self::TOGGLE_ATTRS,
        ]);
        $builder->add('entryPointDescription', TextType::class, [
            'required' => false,
        ]);
        $builder->add('allowSubmit', CheckboxType::class, [
            'required' => false,
            'attr' => self::TOGGLE_ATTRS,
        ]);
        $builder->add('allowJudge', CheckboxType::class, [
            'required' => false,
            'attr' => self::TOGGLE_ATTRS,
        ]);
        $builder->add('timeFactor', TextType::class, [
            'input_group_after' => '&times;',
            'help' => 'Be aware that different language runners have different startup times. For more information see the <a href="' . htmlspecialchars($this->assets->getUrl('doc/manual/html/config-advanced.html') . '#executables-with-a-timefactor', ENT_QUOTES, 'UTF-8') . '">manual</a>.',
            'help_html' => true,
        ]);
        $builder->add('compileExecutable', EntityType::class, [
            'label' => 'Compile script',
            'class' => Executable::class,
            'required' => false,
            'placeholder' => '-- no executable --',
            'choice_label' => 'execid',
            'query_builder' => fn(EntityRepository $er) => $er
                ->createQueryBuilder('e')
                ->where('e.type = :compile')
                ->setParameter('compile', 'compile')
                ->orderBy('e.execid'),
        ]);
        $builder->add('extensions', CollectionType::class, [
            'error_bubbling' => false,
            'entry_type' => TextType::class,
            'entry_options' => ['label' => false],
            'allow_add' => true,
            'allow_delete' => true,
        ]);
        $builder->add('filterCompilerFiles', CheckboxType::class, [
            'label' => 'Filter files passed to compiler by extension list',
            'required' => false,
            'attr' => self::TOGGLE_ATTRS,
        ]);
        $builder->add('compilerVersionCommand', TextType::class, [
            'label' => 'Compiler version command',
            'required' => false,
        ]);
        $builder->add('runnerVersionCommand', TextType::class, [
            'label' => 'Runner version command',
            'required' => false,
        ]);
        $builder->add('contests', EntityType::class, [
            'class'         => Contest::class,
            'required'      => false,
            'choice_label'  => 'name',
            'multiple'      => true,
            'by_reference'  => false,
            'query_builder' => fn(EntityRepository $er) => $er
                ->createQueryBuilder('c')
                ->orderBy('c.name'),
        ]);
        $builder->add('problems', EntityType::class, [
            'class'         => Problem::class,
            'required'      => false,
            'choice_label'  => 'name',
            'multiple'      => true,
            'by_reference'  => false,
            'query_builder' => fn(EntityRepository $er) => $er
                ->createQueryBuilder('p')
                ->orderBy('p.name'),
        ]);
        $builder->add('save', SubmitType::class);

        // Remove ID field when doing an edit.
        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event): void {
            /** @var Language|null $language */
            $language = $event->getData();
            $form     = $event->getForm();

            if ($language && $language->getLangid() !== null) {
                $form->remove('langid');
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Language::class]);
    }
}
