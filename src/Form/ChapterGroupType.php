<?php

namespace App\Form;

use App\Entity\ChapterGroup;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class ChapterGroupType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options)
    {
        $builder
            ->add('name', TextType::class, [
                'attr' => ['class' => 'form__input'],
                'label' => 'Group name:',
                'label_attr' => ['class' => 'form__label'],
                'row_attr' => ['class' => 'form__row'],
            ])
            ->add('save', SubmitType::class, [
                'row_attr' => ['class' => 'form__row form__row--button'],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver)
    {
        $resolver->setDefaults([
            'data_class' => ChapterGroup::class,
        ]);
    }
}
